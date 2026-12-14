# CI: тестовете в GitHub Actions · Tests on GitHub Actions (CI-1)

Целият PHPUnit пакет се пуска автоматично в GitHub, разделен на 8 паралелни части. Не е нужен `--full` на собствения компютър.
The whole PHPUnit suite runs automatically on GitHub, split into 8 parallel shards. A local `--full` is no longer needed.

## 1. Какво се пуска · What runs

* Преди тестовете CI строи фронтенда · Before the tests CI builds the front-end: `npm ci && npm run build` (`public/build` не е в git · is not in git; `@vite` иска манифеста · needs the manifest).
* Тестовете фиксират `APP_URL=http://localhost:8000` във `phpunit.xml`, затова не зависят от локалния `.env`. · The tests pin `APP_URL=http://localhost:8000` in `phpunit.xml`, so they do not depend on the local `.env`.
* В CI настройките на базата са променливи на средата на процеса (там няма `.env.testing`). · In CI the DB settings are process environment variables (there is no `.env.testing` in CI).
* Кога · When: всеки `git push` към `main`, всеки pull request, и ръчно (**Actions → Tests → Run workflow**). По-нов push към същия клон спира по-старото пускане. · every push to `main`, every pull request, and manually; a newer push to the same ref cancels the older run. (Седмичното пускане е само за „Dependency audit“, вж. по-долу · the weekly run is the dependency audit only, see below.)
* Файл · File: `.github/workflows/tests.yml`. 8 задачи (`shard 1…8`), всяка на `ubuntu-24.04` с MySQL 8.4 контейнер (базата `easyco_testing`, само за тази задача), PHP 8.3, Node 24 (няколко теста пускат скриптове под node). · 8 jobs, each on `ubuntu-24.04` with a MySQL 8.4 service container, PHP 8.3 and Node 24.
* Разделянето е по **тестов файл**, балансирано по **измерено време** · Sharding is by test **file**, balanced by **measured time** (PERF-T1): `scripts/ci/shard.php` взима всички `*Test.php` от тестовите пакети на `phpunit.xml` и ги разпределя от най-бавния към най-бързия, всеки в шарда с най-малко време досега. Времената са в `scripts/ci/test-durations.json`; нов файл без измерване тежи колкото средния (медианата). `--verify` проверява, че шардовете са точно целият списък, всеки файл веднъж (пуска се първо във всеки шард), и отпечатва измерените секунди на всеки. · takes every `*Test.php` of the `phpunit.xml` testsuites and gives them out longest first, each to the shard with the least time so far. Times come from `scripts/ci/test-durations.json`; a file without a measurement weighs the median. `--verify` proves the shards are exactly the full list and prints the measured seconds of each.
* Обновяване на времената (когато `--verify` покаже много неизмерени файлове или неравни шардове) · Refreshing the times: свалете артефактите `junit-shard-N` от едно зелено пускане и · download the `junit-shard-N` artifacts of one green run, then `php scripts/ci/shard.php --record=junit-shard-1.xml,junit-shard-2.xml,…` и комитнете JSON файла · and commit the JSON file.
* Броят шардове е дължината на списъка `matrix.shard` в `tests.yml` (скриптът го получава от `strategy.job-total`); `tests/Unit/Ci/ShardCoverageTest.php` проверява с 8. · The number of shards is the length of `matrix.shard`; `ShardCoverageTest` checks with 8.
* Не се пуска · Not in CI: браузърните скриптове `tests/Browser/*.mjs`, всичко, което иска Laragon или снимките на собственика. · the Playwright scripts and anything needing Laragon or the owner's photos.
* Без тайни · No secrets: паролата на базата и `APP_KEY` са еднократни за задачата; логовете са публични. · the DB password and `APP_KEY` are throw-away values of the job; logs are public.

### „Dependency audit“ · the dependency audit job (SEC-DEP)

Отделна задача, извън шардовете: проверява заключените зависимости за известни уязвимости. Не инсталира нищо, чете само `composer.lock` и `package-lock.json`. · A job of its own, outside the shards: it checks the locked dependencies for known vulnerabilities. Nothing is installed; it reads the two lock files only.

| Стъпка · Step | Команда · Command | Кога пада · Fails on |
|---|---|---|
| Composer audit | `composer audit --locked` | всяка уязвимост, без значение от тежестта · any advisory, whatever the severity |
| npm audit | `npm audit --audit-level=high` | `high` и `critical`; по-ниските само се отпечатват · high and critical; lower ones are printed |

* Двете стъпки се пускат и когато първата падне. · Both steps run even when the first one fails.
* Изоставени (abandoned) пакети се отпечатват, но не спират задачата: `composer.json` → `config.audit.abandoned: "report"` (Composer 2.9 по подразбиране спира). · Abandoned packages are reported, not failed (`config.audit.abandoned: "report"`; Composer 2.9 would fail by default).
* Кога · When: при всеки push към `main` и всеки pull request, ръчно, и **всеки понеделник в 05:17 UTC** (`schedule`), за да излизат новите предупреждения и без push. При планираното пускане шардовете и Varnish не се пускат. · On every push to `main` and pull request, manually, and every Monday 05:17 UTC; the weekly run does not run the shards or Varnish.
* Планираните пускания тръгват само от основния клон. В публично репо GitHub ги спира след 60 дни без активност. · Scheduled runs come from the default branch only; GitHub disables them in a public repository after 60 days without activity.

**Червена задача · A red run:** първо обнови пакета (`composer update <пакет> --with-dependencies`, `npm audit fix` без `--force`), никога общ `composer update`. · First update the package; never a blanket `composer update`.

**Одобрено изключение · An owner-approved ignore.** Само когато няма поправка или тя иска голяма промяна, и само с решение на собственика за **всяка уязвимост поотделно**. Днес няма нито едно. · Only when there is no fix, or it needs a big change, and only by the owner's decision, one advisory at a time. There is none today.

* Composer: в `composer.json`, ключът е ID-то на уязвимостта (GHSA или CVE), стойността е причината с кой и кога я е одобрил. Composer отпечатва причината при всяко пускане. Никога не се игнорира цял пакет. · In `composer.json`, keyed by the advisory id, the value is the reason with who approved it and when; Composer prints it on every run. Never ignore a whole package.

```json
"config": {
    "audit": {
        "abandoned": "report",
        "ignore": {
            "GHSA-xxxx-xxxx-xxxx": "Защо не засяга EasyCo, какво чакаме. Одобрено от собственика на ГГГГ-ММ-ДД."
        }
    }
}
```

* npm: `npm audit` няма изключване по уязвимост. Ако потрябва, това е отделна задача (филтър върху `npm audit --json` със списък ID и причина, или `overrides` в `package.json` с изрично одобрение). Прагът `--audit-level` не се вдига заради един пакет. · npm has no per-advisory ignore: it would be a task of its own; the level is never raised for one package.
* Изключенията се преглеждат при всяко обновяване на пакета и се махат, щом има поправка. · Every ignore is reviewed at each update of the package and removed once a fix exists.

## 2. Как се чете червено пускане · How to read a red run

1. На коммита / в **Actions** отворете червения шард. · Open the red shard on the commit / in **Actions**.
2. Горе в **Summary** има таблица (tests / passed / failed / skipped) и имената на падналите тестове. · The job summary lists the counts and the failing test names.
3. Пълният изход е в стъпка **PHPUnit**; JUnit XML е в *Artifacts* (`junit-shard-N`, 7 дни). · Full output is in the **PHPUnit** step; the JUnit XML is an artifact for 7 days.
4. Един червен шард не спира останалите (`fail-fast: false`). GitHub праща писмо при червено. · One red shard does not stop the others; GitHub mails on a failure.

## 3. Как се пуска само един шард · Re-running one shard

* В GitHub: пускането → **Re-run jobs → Re-run failed jobs** (или само избрания шард). · In GitHub: the run → **Re-run failed jobs**.
* Локално · Locally (един шард, примерно първите 5 файла · one shard, e.g. the first 5 files):

```
php scripts/ci/shard.php --shard=1 --limit=5      # пише phpunit.shard.xml · writes phpunit.shard.xml
DB_DATABASE=<частната тестова база> APP_ENV=testing vendor/bin/phpunit --configuration phpunit.shard.xml
rm phpunit.shard.xml
```

Без `--limit` е целият шард. `rt.sh` остава непроменен за целеви пускания. · Without `--limit` it is the whole shard. `rt.sh` stays as is for targeted runs.

## 4. `--full` локално · local `--full`

За големи задачи пуснете целевото (`./rt.sh <път>`); целият пакет го пуска CI след push, а собственикът го пуска веднъж на ден, паралелно (вж. `CLAUDE.md`, „Build / test“). · For big tasks run the targeted tests; CI runs the whole suite after the push, and the owner runs it once a day, in parallel (see `CLAUDE.md`, "Build / test").
