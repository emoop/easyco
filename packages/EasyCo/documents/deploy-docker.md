# Deploy с Docker / Coolify · Deploy with Docker / Coolify (DOCKER-1)

Всички файлове са общи — нищо специфично за един сайт няма в репото; всичко идва от променливи на средата (`.env.docker.example`).
All files are generic — nothing site-specific lives in the repo; everything comes from environment variables (`.env.docker.example`).

Локалната разработка остава на **Laragon**. Docker е само за сървъра. · Local development stays on **Laragon**. Docker is for the server only.

> **Статус · Status.** Написано без Docker на машината на разработчика (`docker` липсва). `docker compose config`, build-ът и проверките в раздел 5 са **за проверка на сървъра** — не са изпълнявани. · Written on a machine without Docker. `docker compose config`, the image build and the checks in section 5 are **to be verified on the server** — they have not been run.

---

## 1. Какво е стекът · What the stack is

```
Интернет / Internet
      │  HTTPS (Let's Encrypt)
 ┌────▼─────────────┐
 │ Coolify proxy    │  TLS ends here; sets X-Forwarded-Proto / X-Forwarded-For
 └────┬─────────────┘
 ┌────▼─────┐   ┌──────┐   ┌──────────────┐
 │ varnish  ├──►│ web  ├──►│ app          │  php-fpm 8.3 (migrations on start)
 │ (pass-all│   │nginx │   └──────┬───────┘
 │  until P8│   └──────┘          │
 └──────────┘      ┌──────────────┼───────────────┬───────────┐
                   │ queue        │ scheduler     │ mysql 8   │ redis
                   │ queue:work   │ schedule:work │ (volume)  │ (cache/locks)
                   └──────────────┴───────────────┴───────────┘
 mailpit  — само за тест (profile "staging") · test environments only (profile "staging")
```

* `app`, `queue`, `scheduler` = **един образ** · **one image**. Само `app` пуска миграциите · Only `app` runs migrations.
* Опашката остава на **database** драйвера (както е в приложението днес); кеш и ключалки — **redis**; сесии — **database**. · The queue stays on the **database** driver (as the app uses today); cache/locks — **redis**; sessions — **database**.
* Redis без запис на диск: рестартът го изпразва; ключовете „завинаги" се смятат наново при липса, а при натиск на паметта (`volatile-lru`) се изхвърлят само ключове с TTL. · Redis has no persistence: a restart empties it; "forever" keys are recomputed on a miss, and under memory pressure (`volatile-lru`) only keys with a TTL are evicted.
* MySQL **8.4** (LTS). Версиите на образите са закачени (redis 7.4, nginx 1.27, varnish 7.6, mailpit v1.21.8) — без `latest`; сменят се умишлено. · Image versions are pinned — changed on purpose.
* Varnish VCL-ът е във собствен образ (`target: varnish`), без bind mount. · The VCL is baked into its own image.
* **Правило за опашката · Queue rule:** `DB_QUEUE_RETRY_AFTER` (3700) > най-дългия timeout на задача (3600, `DeleteUnusedMediaJob`); `QUEUE_WORKER_TIMEOUT` (90) < `DB_QUEUE_RETRY_AFTER`. Нова по-дълга задача → вдигнете първото. · `DB_QUEUE_RETRY_AFTER` must exceed the longest job timeout; the worker `--timeout` must stay below it.
* Томове · Volumes: `storage` (качени файлове, медия, логове · uploads, media, logs), `mysql`.
* Varnish **кешира страниците на магазина** (P8c-1): правилата са в `docker/varnish/rules.vcl.tpl`, виж «Кеш на страниците» в края. **Не го пускайте на сървър, докато `CACHE_PURGER` е `null`**: страница, която е променена в админа, би се виждала стара до 7 дни. · Varnish **caches the storefront pages** (P8c-1): the rules are in `docker/varnish/rules.vcl.tpl`, see «Page cache» at the end. **Do not deploy it to a server while `CACHE_PURGER` is `null`**: a page edited in the admin would show the old copy for up to 7 days.

---

## 2. Подготовка на сървъра · Server preparation (Ubuntu 24.04)

Като root на новия сървър · As root on the fresh server (`<sudo-user>` = вашият sudo потребител, напр. `deploy`; името е произволно · your sudo user, e.g. `deploy`; any name works):

```bash
adduser <sudo-user> && usermod -aG sudo <sudo-user>
rsync --archive --chown=<sudo-user>:<sudo-user> ~/.ssh /home/<sudo-user>      # копира вашия SSH ключ · copies your SSH key
```

От друг терминал проверете, че `ssh <sudo-user>@SERVER` работи, **после** укрепете sshd (виж „sshd" по-долу; **не** с голо `PermitRootLogin no`). · In another terminal confirm `ssh <sudo-user>@SERVER` works, **then** harden sshd (see "sshd" below; **not** with a bare `PermitRootLogin no`).

Часова зона и swap · Timezone and swap (8 GB машина · an 8 GB machine: swap 4G):

```bash
sudo timedatectl set-timezone UTC
sudo fallocate -l 4G /swapfile && sudo chmod 600 /swapfile
sudo mkswap /swapfile && sudo swapon /swapfile
echo '/swapfile none swap sw 0 0' | sudo tee -a /etc/fstab
echo 'vm.swappiness=10' | sudo tee /etc/sysctl.d/99-swappiness.conf && sudo sysctl --system
```

Автоматични актуализации за сигурност · Automatic security updates:

```bash
sudo apt update && sudo apt install -y unattended-upgrades
sudo dpkg-reconfigure -plow unattended-upgrades
```

### Защитна стена · Firewall

**Външната защитна стена на доставчика е задължителна.** Портовете, публикувани от Docker, **заобикалят `ufw`** (Docker пише директно правила в `iptables`), така че правило в `ufw` не ги затваря. Политика във външната стена: **входящи само TCP 22, 80, 443; всичко друго се отхвърля.** · **The provider's external firewall is required.** Docker-published ports **bypass `ufw`** (Docker writes its own `iptables` rules), so a `ufw` rule does not close them. Policy at the external firewall: **allow incoming TCP 22/80/443 only, drop everything else.**

Напр. `coolify-proxy` публикува и **8080** (таблото на Traefik); само външната стена го държи затворено. · E.g. `coolify-proxy` also publishes **8080** (the Traefik dashboard); only the external firewall keeps it closed.

`ufw` на хоста остава като втори слой за самия хост (не за контейнерите) · `ufw` stays as a second layer for the host itself (not for containers):

```bash
sudo ufw default deny incoming && sudo ufw default allow outgoing
sudo ufw allow 22/tcp && sudo ufw allow 80/tcp && sudo ufw allow 443/tcp
sudo ufw enable
```

**Няма правило за порт 8000**: таблото на Coolify никога не е публично (раздел 3). · **No rule for port 8000**: the Coolify dashboard is never public (section 3).

### sshd

`PermitRootLogin no` **чупи Coolify**: той управлява `localhost` през SSH като root от Docker мрежата си. Затова drop-in `/etc/ssh/sshd_config.d/00-easyco.conf` (`00-`, за да се чете първи; първата стойност печели · `00-` so it is read first: the first value wins):

```
PermitRootLogin no
PasswordAuthentication no
KbdInteractiveAuthentication no
PubkeyAuthentication yes
AllowUsers <sudo-user> root@127.0.0.1 root@10.0.0.0/8 root@172.16.0.0/12 root@192.168.0.0/16

Match Address 127.0.0.1,10.0.0.0/8,172.16.0.0/12,192.168.0.0/16
    PermitRootLogin prohibit-password
```

`PermitRootLogin no` breaks Coolify, which manages localhost over SSH as root from its Docker network. The `Match` block lets root in with a key from the local / Docker ranges only; `AllowUsers` lists who may log in at all.

```bash
sudo sshd -t && sudo systemctl restart ssh      # проверка на синтаксиса, после рестарт · syntax check, then restart
ssh root@SERVER                                 # ОТВЪН трябва да откаже · from OUTSIDE it must be denied
```

Не затваряйте текущата сесия, докато нов вход като `<sudo-user>` не работи от друг терминал. · Keep your current session open until a new login as `<sudo-user>` works from another terminal.


---

## 3. Coolify

1. **Инсталация · Install**: само с официалната команда от документацията · only with the official command from the docs: <https://coolify.io/docs/get-started/installation>
2. **Архив на `/data/coolify/source/.env`** (собственият `APP_KEY` на Coolify) **извън сървъра, веднага след инсталацията**: без него Coolify не може да чете запазените си тайни след преинсталация. · **Back up `/data/coolify/source/.env`** (Coolify's own `APP_KEY`) **off the server right after install**: without it Coolify cannot read its stored secrets after a reinstall.
3. **Таблото на Coolify никога не е публично** (порт 8000 не се отваря никъде). Достъп само през SSH тунел · **The dashboard is never public.** Reach it only through an SSH tunnel:

   ```bash
   ssh -L 8000:localhost:8000 -L 6001:localhost:6001 -L 6002:localhost:6002 <sudo-user>@SERVER
   # после · then open http://localhost:8000
   ```

   Без 6001/6002 таблото показва „Cannot connect to real-time service". · Without 6001/6002 the dashboard shows "Cannot connect to real-time service".
4. **Първият администратор** се създава в първите **10 минути** след инсталацията; първият, който отвори страницата, я взима. Ако ги изпуснете: `sudo docker restart coolify`. · **Create the first admin within 10 minutes** of the install; whoever opens it first owns it. If you miss that: `sudo docker restart coolify`.
5. **Достъп до репото · Repository access:** ресурс **„Private Repository (with Deploy Key)"**, build pack **Docker Compose**, файл `/docker-compose.yml`.
   * Генерирайте **ED25519** ключ в Coolify → Keys & Tokens; добавете го в GitHub → repo Settings → Deploy keys, **само за четене (read-only)**. · Generate an **ED25519** key in Coolify → Keys & Tokens; add it in GitHub → repo Settings → Deploy keys, **read-only**.
   * Защо не GitHub App: callback-ът и webhook-овете му изискват таблото да е публично достъпно, а нашето не е. · Why not the GitHub App: its callback and webhooks need the dashboard to be publicly reachable, and ours is not.
   * **Последица · Consequence:** няма автоматичен deploy при push; deploy-вате с бутона **Deploy / Redeploy**. · no auto-deploy on push; deploy with the **Deploy / Redeploy** button.
   * Когато Smart Scan предложи да импортира `.env.example`: **не**; той е за локална разработка. · When Smart Scan offers to import `.env.example`: **don't**; that file is for local development.
6. **Променливи · Environment variables**: от `.env.docker.example`. Coolify показва всяка `${VAR}` от compose файла. Задължителни · Required: `APP_URL`, `DB_PASSWORD`, `DB_ROOT_PASSWORD`, **`PRIVACY_HASH_KEY`** (раздел 5); препоръчително · recommended: `APP_KEY` (раздел 5). За тест сървър · For a test server: `EASYCO_NOINDEX=true`, `EASYCO_MAIL_SANDBOX=true`, `EASYCO_BASIC_AUTH_USER/PASSWORD`, `SESSION_DOMAIN=<your-domain>`, `SESSION_SECURE_COOKIE=true`. **`COMPOSE_PROFILES=staging` се добавя на ръка**: не е `${}` препратка, затова Coolify не я показва. · **`COMPOSE_PROFILES=staging` is added by hand**: it is not a `${}` reference, so Coolify does not list it.
   * След редакция във **Developer view** проверете **всяка** задължителна стойност в **Normal view**: при първия ни deploy `APP_KEY` остана празен, а останалите се запазиха. · After editing in **Developer view**, check every required value in **Normal view**: in our first deploy `APP_KEY` stayed empty while the rest were saved.
   * Проверка в контейнера `app`, без да печатате тайни · Check inside the `app` container without printing secrets: `printenv APP_KEY | wc -c` → **52**, `printenv PRIVACY_HASH_KEY | wc -c` → **65**, `printenv DB_PASSWORD | wc -c` → дължината на паролата + 1 · the password length + 1.
   * След промяна на compose файла в репото натиснете **„Reload Compose"**, за да види Coolify новите `${VAR}`. · After a compose change in the repo press **"Reload Compose"** so Coolify sees new `${VAR}`s.
7. **Домейн · Domain** (Coolify 4.7 има отделни полета · has separate fields): Service = **`varnish`**, Protocol `https`, Domain `<your-domain>`, **Port `80`**. Портът по подразбиране е 3000 и е **грешен** за нас. · The default port is 3000, which is **wrong** for us.
   * Coolify предупреждава „Unrecognized internal port 80": отговорете **„Use This Port Anyway"**: varnish слуша на 80. · Coolify warns "Unrecognized internal port 80": answer **"Use This Port Anyway"**: varnish listens on 80.
   * Coolify сам добавя и `www.<your-domain>`. **Махнете този ред**, освен ако има DNS запис за него: иначе заявките за сертификат за него се провалят и се броят към лимитите на Let's Encrypt. · Coolify also adds `www.<your-domain>` by itself. **Remove that row** unless a DNS record exists for it; otherwise the certificate requests for it fail and count against Let's Encrypt limits.
   * Нищо друго не получава домейн. · No other service gets a domain.
8. HTTPS (Let's Encrypt): Coolify го издава сам, когато DNS сочи към сървъра (раздел 4). · Coolify issues it itself once DNS points to the server.
9. **Изходяща поща · Outgoing mail:** някои доставчици (netcup по подразбиране) **блокират изходящи 25/465/587**. Затова в админа (Админ → Поща) изберете **Brevo** или **MailerSend** и въведете **API ключ**: пощата тръгва по HTTPS (443) и блокадата не пречи. SMTP остава под „Още“ и иска махане на блокадата (или порт 2525, ако доставчикът го поддържа). Ключът се въвежда само в админа, никога в репото или в `.env.example`. · Some providers (netcup by default) **drop outgoing 25/465/587**. So in the admin (Admin → Mail) choose **Brevo** or **MailerSend** and enter an **API key**: mail then leaves over HTTPS (443). SMTP stays under "More" and needs the block removed (or port 2525 if the provider offers it). The key is typed in the admin only, never in the repository.
   * **След промени по изпращането на поща рестартирайте опашката** (`queue:restart`; Coolify deploy я стартира наново). Без жив `queue` процес писмата чакат. · **After a change to mail sending, restart the queue worker**; without a live `queue` process mail waits.

Mailpit UI не е в интернет: слуша само на `127.0.0.1:8025` на сървъра · The Mailpit UI is not on the internet: it listens on the server's `127.0.0.1:8025` only:

```bash
ssh -L 8025:127.0.0.1:8025 <sudo-user>@SERVER      # после http://localhost:8025 · then open http://localhost:8025
```

---

## 4. DNS

В DNS панела на доставчика, който държи зоната на домейна ви, добавете запис · At the provider that hosts your domain zone add:

| Type | Name | Value |
|------|------|-------|
| A | `dev` | IPv4 на сървъра · the server's IPv4 |

Проверка · Check (от Windows / from any machine): `nslookup <your-domain>` — трябва да върне IP-то на сървъра · must return the server's IP (propagation can take minutes).

* Ако зоната има wildcard `*` запис, изричният `dev` A запис **печели** пред него; нищо друго не се сменя. · If the zone has a wildcard `*` record, an explicit `dev` A record **wins** over it; nothing else needs to change.
* Преди да обвинявате разпространението, питайте **собствения name server на зоната** · Before blaming propagation, ask the zone's own nameserver: `nslookup <host> <ns>`.
* Резолверите могат да пазят стария wildcard отговор до изтичане на TTL. · Resolvers may keep the old wildcard answer up to its TTL.

---

## 5. Първа инсталация · First install

**Най-чистият път · Cleanest path:** генерирайте ключ преди първия deploy и го сложете в Coolify · generate a key before the first deploy and put it into Coolify:

```bash
echo "base64:$(openssl rand -base64 32)"      # → APP_KEY (запазете копие · keep a copy)
```

След първия deploy, в контейнера `app` (Coolify → услугата → Terminal, или `docker exec -it`), **веднъж** · After the first deploy, inside the `app` container, **once**:

```bash
easyco-install          # = docker/install.sh
```

Скриптът · The script: (1) ако `APP_KEY` е празен — печата ключ и спира (сложете го в Coolify, redeploy, пуснете пак) · if `APP_KEY` is empty it prints one and stops; (2) `migrate --force`; (3) сийдъри · seeders: `PricingSystemListsSeeder`, `StaffSystemRolesSeeder`, `ContentDraftsSeeder` (**не** `DatabaseSeeder` — той прави демо потребител · it creates a demo user); (4) `php artisan staff:create-administrator` — пита име / e-mail / парола, без стойности по подразбиране · prompts, no defaults.

**`PRIVACY_HASH_KEY` (ACC-4a) · ключ за поверителността: задължителна в продукция · required in production.** Подава се на `app`, `queue` и `scheduler` през `docker-compose.yml`. Ако е празна, стекът **стартира**, но `app` печата предупреждение при всеки старт, `php artisan about` показва `MISSING`, а заявките за забравяне се отказват · It reaches `app`, `queue` and `scheduler` through `docker-compose.yml`. If empty the stack **still starts**, but `app` logs a warning at every start, `php artisan about` shows `MISSING`, and forget requests are refused. Генериране · Generate: `php -r 'echo bin2hex(random_bytes(32));'` (или · or `openssl rand -hex 32`). Втора променлива, от същия вид като `APP_KEY`: ако е празна, `easyco-install` печата стойност (64 hex знака) и спира; сложете я в Coolify, redeploy, пуснете скрипта пак · A second variable like `APP_KEY`: if empty, `easyco-install` prints a value (64 hex characters) and stops; put it into Coolify, redeploy, run the script again. Ключът пази хешовете на дневника на забравените и списъка за потискане · It keys the hashes of the forget log and the suppression list. **Никога не го сменяйте след пускане в продукция и го архивирайте заедно с `.env`** · **never change it after go-live and back it up together with `.env`**: загубен или сменен ключ прави всички съществуващи потискания неразпознаваеми · a lost or changed key makes every existing suppression unmatchable. Без ключ (извън local/testing) заявките за забравяне се отказват с ясна грешка · Without it (outside local/testing) forget requests are refused with a clear error.

**След `easyco-install` · After `easyco-install`:**
* Първото пускане върху празна база оставя `queue` и `scheduler` да се рестартират в цикъл срещу липсващи таблици; **рестартирайте ги веднъж** след инсталацията. · The first run on an empty database leaves `queue` / `scheduler` restarting against missing tables; **restart them once** after the install. По име на услуга · By service name (Coolify добавя префикси на контейнерите · Coolify prefixes container names):

  ```bash
  for svc in queue scheduler; do sudo docker restart $(sudo docker ps -aq --filter label=com.docker.compose.service=$svc); done
  ```

  (или Coolify → услугата `queue` / `scheduler` → Restart · or Coolify → the `queue` / `scheduler` service → Restart.)
* Ако полето за e-mail на `staff:create-administrator` отхвърли адреса, проверете **клавиатурната подредба**: кирилска буква изглежда като латинска. Командата може да се пусне и отделно · If the e-mail prompt rejects the address, check the **keyboard layout**: a Cyrillic letter looks the same as a Latin one. The command can be run on its own: `php artisan staff:create-administrator`.

**Здравни проверки · Healthchecks (DEP-2):** `app` и `web` се проверяват по php-fpm / `/up`. `scheduler`: задачата `scheduler-heartbeat` пипа файл всяка минута; здрав, докато е по-млад от 3 минути. `queue`: планировчикът пуска `QueueHeartbeat` на 2 минути, работникът пипа файл; здрав, докато е по-млад от 6 минути (доказва, че задачите се изпълняват от край до край; дълъг backlog се вижда като `unhealthy`). Първите минути след старт са `start_period`. · `app` / `web` are probed via php-fpm / `/up`. `scheduler`: the `scheduler-heartbeat` task touches a file every minute; healthy while younger than 3 minutes. `queue`: the scheduler dispatches `QueueHeartbeat` every 2 minutes, the worker touches a file; healthy while younger than 6 minutes (proves jobs run end to end; a long backlog shows as `unhealthy`).

**Проверки · Checks** (browser, зад site password ако е зададена · behind the site password if set):
- `/up` → 200 · начална страница · home · страница на продукт · product page · количка · cart · `/admin/login` → 200, вход · login.
- Тестова поръчка → писмото е в Mailpit (през SSH тунела) · a test order → the mail is in Mailpit (through the tunnel).
- `curl -sI https://<your-domain>/` → `X-Robots-Tag: noindex, nofollow`; `curl https://<your-domain>/robots.txt` → `Disallow: /`.

---

## 6. Резервни копия · Backups

**Избор · Choice:** cron на **хоста** (не вътре в Coolify) — работи и ако Coolify се преинсталира; не зависи от версията му. · A **host** cron job (not inside Coolify) — survives a Coolify reinstall and does not depend on its version.

`/usr/local/bin/easyco-backup.sh` (`chmod 700`, собственик root · owned by root):

```bash
#!/bin/bash
set -euo pipefail
DEST=/var/backups/easyco; mkdir -p "$DEST"; STAMP=$(date +%F)

DB=$(docker ps --filter "label=com.docker.compose.service=mysql" --format '{{.Names}}' | head -n1)
docker exec "$DB" sh -c 'mysqldump -uroot -p"$MYSQL_ROOT_PASSWORD" --single-transaction --routines --triggers "$MYSQL_DATABASE"' \
  | gzip > "$DEST/db-$STAMP.sql.gz"

VOL=$(docker volume ls --format '{{.Name}}' | grep -E '(^|_)storage$' | head -n1)
docker run --rm -v "$VOL":/data:ro -v "$DEST":/backup alpine tar czf "/backup/storage-$STAMP.tar.gz" -C /data .

find "$DEST" -type f -mtime +7 -delete        # пази 7 дни · keep 7 days
```

```bash
echo '30 2 * * * root /usr/local/bin/easyco-backup.sh >> /var/log/easyco-backup.log 2>&1' | sudo tee /etc/cron.d/easyco-backup
```

Проверете, че имената на контейнера и тома се намират (`docker ps`, `docker volume ls`) — Coolify добавя свои префикси. · Check that the container and volume names are found — Coolify adds its own prefixes.

**Възстановяване · Restore:**

```bash
gunzip -c /var/backups/easyco/db-ДАТА.sql.gz | docker exec -i "$DB" sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" "$MYSQL_DATABASE"'
docker run --rm -v "$VOL":/data -v /var/backups/easyco:/backup alpine sh -c 'cd /data && tar xzf /backup/storage-ДАТА.tar.gz'
```

Копията са на същия сървър — копирайте ги и навън (напр. `rsync` към друга машина). Преди рискови стъпки правете **netcup snapshot**. · The copies sit on the same server — also copy them off-site (e.g. `rsync`). Take a **netcup snapshot** before risky steps.

---

## 7. Ежедневна работа · Daily work

* `git push` → Coolify прави deploy. При старт `app` пуска миграциите, `optimize` и `queue:restart`. · `git push` → Coolify deploys; on start `app` runs migrations, `optimize` and `queue:restart`.
* **Логове · Logs:** Coolify → ресурс → услуга → Logs; или `docker logs -f <контейнер>`. Приложението логва към stderr (`LOG_CHANNEL=stderr`). · Coolify → service → Logs, or `docker logs -f <container>`; the app logs to stderr.
* **Artisan:** в Terminal на `app` · in the `app` Terminal: `php artisan about`, `php artisan queue:failed`, …
* **Връщане назад · Rollback:** Coolify → Deployments → наново deploy на предишния commit (или `git revert` + push). Миграциите вървят само напред: ако deploy-ът е пуснал миграция, първо върнете базата от копие. · redeploy the previous commit from Coolify's deployment list (or `git revert` + push). Migrations only go forward: if the bad deploy ran a migration, restore the database from a backup first.
* **Изтегляне на лични данни (ACC-4c) · Personal-data exports:** ZIP файловете са в `storage/app/private/privacy-exports/`, т.е. в тома `storage` (не са публично достъпни) и се трият след 7 дни от `privacy:prune-exports`. · The ZIPs live in `storage/app/private/privacy-exports/`, i.e. in the `storage` volume (never web-reachable), and `privacy:prune-exports` deletes them after 7 days.
* За ops · For ops: `php artisan privacy:export <email> [--sync]` стартира износ (опашка `default`; `--sync` го прави веднага) и печата номера на заявката и статуса. · starts an export (queue `default`; `--sync` builds it now) and prints the request id and status. Сваля се само от админа, `/admin/privacy/exports/{uuid}`, право `privacy_manage`. · Only admin downloads it, permission `privacy_manage`.
* **Потвърждение на самоличност (ACC-4d) · Identity confirmation:** `php artisan privacy:ask-confirmation <email> <export|erase>` праща писмо с връзка (7 дни) и печата само номера и статуса; страницата е `/account/privacy/confirm`, не се кешира. · mails the link (7 days) and prints only the id and status; the page is `/account/privacy/confirm`, never cached. Нищо не се изнася и не се трие при потвърждение. · A confirmation exports and erases nothing.

---

## 7a. Инсталиране на модул · Installing a module (MOD-5)

Модулът е composer пакет от тип `easyco-module` (`module-api.md`). Ядрото не го знае по име; `composer.json` и `composer.lock` на хранилището **никога не се променят**. · A module is a composer package of type `easyco-module`. The core knows no module by name; the repository's `composer.json` and `composer.lock` are **never changed**.

`scripts/install-modules.php` чете `EASYCO_MODULES` (JSON списък; празно или липсва = не прави нищо) · reads `EASYCO_MODULES` (a JSON list; empty or absent = does nothing):

```json
[{"package":"<vendor>/<name>","constraint":"<^x.y>","repository":{"type":"vcs","url":"https://<host>/<vendor>/<name>.git"}}]
```

`repository.type` е `vcs` (частно хранилище) или `path` (папка до ядрото, за локална работа) · is `vcs` (a private repository) or `path` (a folder next to the core, for local work). URL с парола/токен се отказва · A URL that carries credentials is refused.

Какво прави · What it does: копира `composer.json`→`composer.modules.json` и `composer.lock`→`composer.modules.lock` (и двата в `.gitignore`), добавя хранилището и изискването **там**, решава с `COMPOSER=composer.modules.json` (частична промяна: всички други заключени версии остават), и **отказва** (нищо не се инсталира), ако резолюцията би променила, добавила или махнала друг пакет, или ако модулът не е от тип `easyco-module`, има composer scripts, плъгин или `bin`. После `composer install --no-scripts` върху тази заключена версия. · copies the two files, adds the repository and the requirement **there**, resolves with `COMPOSER=composer.modules.json` (a partial update: every other locked version stays), and **refuses** (nothing installed) if the resolution would change, add or remove any other package, or if the module is not of type `easyco-module` or has composer scripts, a plugin or `bin`. Then `composer install --no-scripts` against that lock.

**Достъп до частното хранилище · Access to a private repository.** Само през механизмите на composer: `COMPOSER_AUTH` (JSON в средата) или `auth.json` в `COMPOSER_HOME` (извън хранилището). Скриптът не чете, не печата и не записва токена; изходът на composer минава през маскиране. · Only through composer's own mechanisms: `COMPOSER_AUTH` (JSON in the environment) or an `auth.json` in `COMPOSER_HOME` (outside the repository). The script never reads, prints or writes the token; composer's output is masked first.

**Връщане към ядро-само · Back to core-only.** Обикновен `composer install` (от `composer.json` + `composer.lock`) маха модула от `vendor/`. · A plain `composer install` (from `composer.json` + `composer.lock`) removes the module from `vendor/`. После · then `php artisan config:clear` (and `queue:restart` on a server).

### Локално (Laragon) · Local (Laragon)

```
set EASYCO_MODULES=[{"package":"<vendor>/<name>","constraint":"dev-main","repository":{"type":"path","url":"../<module-folder>"}}]
php scripts/install-modules.php
php artisan migrate
```

(PowerShell: `$env:EASYCO_MODULES='[...]'`.) Ключът за модула се поставя в `/admin/modules`. · The module's key is pasted on `/admin/modules`. Докато модулът е в `vendor/`, тестове, които предполагат «няма модул», може да се провалят; върнете се с `composer install`. · While the module is in `vendor/`, tests that assume «no module installed» may fail; return with `composer install`.

### Docker / Coolify

В `Dockerfile` степента `vendor` пуска инсталатора след обикновения `composer install`, **само** ако `EASYCO_MODULES` е зададена (build аргумент, без пароли). Без нея образът е същият като преди; другите търговци не задават нищо. · In the `Dockerfile` the `vendor` stage runs the installer after the plain `composer install`, **only** if `EASYCO_MODULES` is set (a build argument, no credentials). Without it the image is the same as before; other merchants set nothing.

Токенът (`COMPOSER_AUTH`, JSON) стига до тази една `RUN` по един от два начина; кой, решава само коя променлива зададете. `docker-compose.yml` дава на **всяка** услуга с `build:` (app, web, varnish, queue, scheduler) аргументите `EASYCO_MODULES` и `EASYCO_MODULES_AUTH` и secret-а `composer_auth`. `Dockerfile` **никога** не обявява `ARG COMPOSER_AUTH` / `ENV COMPOSER_AUTH` (тест го пази). · The token (`COMPOSER_AUTH`, a JSON) reaches that one `RUN` in one of two ways; which one is decided only by the variable you set. `docker-compose.yml` gives **every** service with `build:` the `EASYCO_MODULES` and `EASYCO_MODULES_AUTH` arguments and the `composer_auth` secret. The `Dockerfile` **never** declares `ARG COMPOSER_AUTH` / `ENV COMPOSER_AUTH` (a test guards it).

**На Coolify (Compose build pack, v4.7.10; проверено на сървъра) работи вариант B. · On Coolify (Compose build pack, v4.7.10; verified on the server) way B works.** Научено · What was learned:
* «Build arguments: Inject build args automatically» кара Coolify да **вмъква `ARG` ред в Dockerfile** за всяка build променлива (APP_KEY, DB_PASSWORD, пароли за поща, токена) — те влизат в историята на build. · makes Coolify **insert an `ARG` line into the Dockerfile** for every build-time variable (APP_KEY, DB_PASSWORD, mail passwords, the token), so they end up in the build history.
* Голо `--build-arg NAME` (без стойност), което Coolify добавя, **не** взема стойността от своя `--env-file`: пристига празно. Стойност, **посочена в `docker-compose.yml`** (`args: EASYCO_MODULES: ${EASYCO_MODULES:-}`), пристига. Затова `EASYCO_MODULES_AUTH` е изброена там. · The bare `--build-arg NAME` (no value) that Coolify adds does **not** get its value from Coolify's `--env-file`: it arrives empty. A value **referenced in `docker-compose.yml`** arrives. That is why `EASYCO_MODULES_AUTH` is listed there.
* Compose build secret от `environment: COMPOSER_AUTH` (вариант A) **не донесе токена** на Coolify v4.7.10. · The Compose build secret from `environment: COMPOSER_AUTH` (way A) **did not deliver the token** on Coolify v4.7.10.

**ЗАДЪЛЖИТЕЛНО · REQUIRED (Coolify):** Advanced → Build → «Build arguments» = **«Managed manually in Dockerfile»**. Иначе Coolify вмъква `ARG` за всяка build променлива, тайните включени, в историята на build. · Otherwise Coolify inserts an `ARG` for every build variable, secrets included, into the build history.

`EASYCO_MODULES` за vcs хранилище в GitHub (само заместители) · `EASYCO_MODULES` for a vcs repository on GitHub (placeholders only):

```json
[{"package":"<vendor>/<name>","constraint":"^1.0","repository":{"type":"vcs","url":"https://github.com/<owner>/<repo>.git"}}]
```

`COMPOSER_AUTH` за същото хранилище (токен само за четене на това едно хранилище) · `COMPOSER_AUTH` for it (a token that can only read that one repository):

```json
{"github-oauth":{"github.com":"<token>"}}
```

#### Лицензен ключ · Licence key

Променлива `EASYCO_LICENCE_PUBLIC_KEYS` · variable `EASYCO_LICENCE_PUBLIC_KEYS`: **Runtime: Available in the container — да · on**; Build time: не е нужно · not needed. Стойност · value: `{"<key id>":"<base64 публичен ключ · public key>"}` (изход на `tools/licence.php keygen`). Без нея няма валиден лиценз. · Without it no licence is valid. Полето в `/admin/modules` приема **лицензния ключ**, издаден с `tools/licence.php issue`, никога секретния ключ за подписване. · The field on `/admin/modules` takes the **licence key** issued with `tools/licence.php`, never the secret signing key.

#### Вариант B — build аргумент (работи на Coolify) · Way B — build argument (works on Coolify)

В Coolify → ресурса → **Environment Variables** · In Coolify → the resource → **Environment Variables**:

| Име · Name | Стойност · Value | Build time: Available during build | Runtime: Available in the container |
|---|---|---|---|
| `EASYCO_MODULES` | JSON отгоре · the JSON above | **да · on** | **НЕ · OFF** |
| `EASYCO_MODULES_AUTH` | **само токенът** · **only the token** (`github_pat_…`) | **да · on** | **НЕ · OFF** |
| `EASYCO_LICENCE_PUBLIC_KEYS` | вж. «Лицензен ключ» · see «Licence key» | не е нужно · not needed | **да · on** |

**`EASYCO_MODULES_AUTH` на Coolify = САМО токенът** (`github_pat_…`, без JSON, без кавички), с **Literal** включено, **Build time** включено, **Runtime** изключено и **Lock** (скрита стойност) на променливата. `Dockerfile` сам прави `{"github-oauth":{"github.com":"<токен>"}}` и не го печата; допустими са само букви, цифри и `_` (интервали, CR и LF в краищата се махат). Coolify може да променя кавичките/скобите на JSON стойност по пътя към build; токенът без JSON не страда от това. · **`EASYCO_MODULES_AUTH` on Coolify = ONLY the token** (`github_pat_…`, no JSON, no quotes), with **Literal** on, **Build time** on, **Runtime** off and the variable **Locked** (hidden value). The `Dockerfile` itself builds `{"github-oauth":{"github.com":"<token>"}}` and never prints it; only letters, digits and `_` are allowed (spaces, CR and LF at the ends are trimmed). Coolify may alter the quotes/braces of a JSON value on its way to the build; a bare token is not affected.

JSON формата (`{"github-oauth":{"github.com":"<token>"}}`) остава за ръчен build: започва с `{` и се ползва както е. · The JSON form (`{"github-oauth":{"github.com":"<token>"}}`) stays for a hand build: it starts with `{` and is used as is. Всичко друго → exit 3. · Anything else → exit 3.

**Кодове на изход на инсталатора · Installer exit codes** (Coolify показва само «exit code: N» на неуспялата стъпка · Coolify shows only «exit code: N» of the failed step):

| Код · Code | Значение · Meaning |
|---|---|
| 0 | готово или няма какво да се прави · done / nothing to do |
| 2 | лош `EASYCO_MODULES` (не е JSON списък, лоша стойност), липсващ `composer.json`/`composer.lock` · bad `EASYCO_MODULES` input, or composer.json/lock missing |
| 3 | токенът не е нито чист токен, нито JSON обект (`Dockerfile`), или `COMPOSER_AUTH` е зададена, но не е валиден JSON обект (инсталатор; не се печата) · the token is neither a bare token nor a JSON object (`Dockerfile`), or `COMPOSER_AUTH` is set but not a valid JSON object (installer; never printed) |
| 4 | composer не можа да реши: мрежа, достъп до хранилището / токен, версии · composer could not resolve: network, repository access / token, versions |
| 5 | отказ от проверката за безопасност (друг пакет би се променил; модулът не е `easyco-module`, има scripts, плъгин или `bin`) · refused by the safety check |
| 6 | `composer install` не успя (или `composer.modules.*` не може да се запише) · `composer install` failed (or the work files could not be written) |
| 7 | проследяваните `composer.json`/`composer.lock` са се променили (не трябва да се случва) · the tracked composer.json/lock changed (must never happen) |

`EASYCO_MODULES_AUTH` е `ARG` **само** в степента `vendor`, никога `ENV`; `RUN` я ползва само ако няма непразен secret файл, и не я печата. Крайните образи (app, web, varnish) само копират от `vendor` и не я съдържат. · `EASYCO_MODULES_AUTH` is an `ARG` in the `vendor` stage **only**, never an `ENV`; the `RUN` uses it only when there is no non-empty secret file, and never prints it. The final images (app, web, varnish) only copy from `vendor` and do not contain it.

**Какво B оставя · What B leaves behind:** стойността е (1) в build кеша на степента `vendor` на build сървъра (и в `docker history` на този кеш/междинен образ, не на работещия), и (2) в запазените променливи на Coolify (в явен вид на хоста). Не е в работещия образ. Ако токенът е изтекъл по някой от тези пътища, го отменете в GitHub. · the value is (1) in the `vendor` stage's build cache on the build server (and in the history of that cache/intermediate image, not of the running one), and (2) in Coolify's stored variables (in plain text on the host). It is not in the running image. If the token may have leaked through either, revoke it on GitHub.

**След смяна на токена · After a token change:** на build сървъра `docker builder prune`, за да не остане старата стойност в кеша. · run `docker builder prune` on the build server so the old value does not stay in the cache.

#### Вариант A — Compose build secret (не работи на Coolify v4.7.10) · Way A — Compose build secret (did not work on Coolify v4.7.10)

**Не донесе токена на Coolify v4.7.10 · Did not deliver the token on Coolify v4.7.10.** Остава в `docker-compose.yml`, безвреден, за хостове, където Compose build secrets работят (напр. ръчно `docker compose build`). · It stays in `docker-compose.yml`, harmless, for hosts where Compose build secrets work (e.g. a hand-run `docker compose build`).

Променлива `COMPOSER_AUTH` (JSON с токена) вместо `EASYCO_MODULES_AUTH`; Build time: **да**, Runtime: **НЕ**. Compose я чете от `secrets: composer_auth: environment: COMPOSER_AUTH` и я монтира като файл за една `RUN`; тя е в никой слой. От изходния код на Compose v5.8.0: непозададена променлива става празна стойност, не грешка. · Variable `COMPOSER_AUTH` (the token JSON) instead of `EASYCO_MODULES_AUTH`; Build time: **on**, Runtime: **OFF**. Compose reads it from `secrets: composer_auth: environment: COMPOSER_AUTH` and mounts it as a file for one `RUN`; it is in no layer. From Compose v5.8.0's source: an unset variable becomes an empty value, not an error.

#### Проверка след deploy · Check after a deploy (the owner runs these)

```
docker exec <app-container> env | grep -i composer          # нищо · nothing
docker exec <app-container> env | grep -i EASYCO_MODULES_AUTH   # нищо · nothing
docker history --no-trunc easyco-app:<tag> | grep -i -E "composer_auth|ghp_|github_pat|oauth"   # нищо · nothing
docker image inspect easyco-app:<tag> --format '{{json .Config.Env}}' | grep -i -E "composer|modules_auth"   # нищо · nothing
docker exec <app-container> sh -c 'ls vendor/<vendor>/<name>/composer.json && ls composer.modules.* 2>&1'   # модулът е там, composer.modules.* няма · the module is there, composer.modules.* is not
```

`docker history` е на **работещия** образ (`app`); степента `vendor` не е в него. (При B: историята на кеша/междинните слоеве на build сървъра съдържа стойността.) · `docker history` is for the **running** image (`app`); the `vendor` stage is not in it. (With B the build server's cache holds the value.)

#### На ръка · By hand

```
export EASYCO_MODULES='[...]'
export COMPOSER_AUTH='{"github-oauth":{"github.com":"<token>"}}'   # само в обвивката, никога във файл от хранилището · only in the shell, never in a file of the repository
docker compose --env-file .env.docker build
```

(`docker-compose.modules.yml` е махнат: основният `docker-compose.yml` вече прави същото. · `docker-compose.modules.yml` was removed: the main `docker-compose.yml` now does the same.)

---

## 8. За други търговци (по-късно) · For other merchants (later)

Същите файлове с друг домейн (`APP_URL`, `SESSION_DOMAIN`, `SANCTUM_STATEFUL_DOMAINS`) и **без** staging превключвателите (`COMPOSE_PROFILES`, `EASYCO_NOINDEX`, `EASYCO_MAIL_SANDBOX`, `EASYCO_BASIC_AUTH_*`) — тогава няма Mailpit, сайтът се индексира, пощата тръгва през избрания в админа транспорт. · The same files with another domain and **without** the staging switches — no Mailpit, the site is indexable, mail goes through the transport chosen in the admin.

---

## Приложение: превключватели и лимити · Appendix: switches and limits

| Променлива · Variable | Ефект · Effect |
|---|---|
| `EASYCO_NOINDEX=true` | `X-Robots-Tag: noindex, nofollow` на всеки отговор + `/robots.txt` `Disallow: /` (в приложението, `App\Http\Middleware\NoIndexResponses`). Не покрива файлове, които nginx сервира директно (картинки, `build/`). |
| `EASYCO_BASIC_AUTH_USER` + `_PASSWORD` | HTTP basic auth за целия сайт **в приложението** (`SiteBasicAuth`): без htpasswd файл, едно и също зад всеки proxy. `/up` е отворен; админът си пази собствения вход. Само при двете зададени. |
| `EASYCO_MAIL_SANDBOX=true` | Всяко писмо отива към Mailpit, **каквото и да е избрано в админа** (`MailConfigurator::apply`, едно място). |
| `TRUSTED_PROXIES` | Докер мрежите (по подразбиране `10/8, 172.16/12, 192.168/16`); никога `*`. |
| Качвания · Uploads | nginx `NGINX_CLIENT_MAX_BODY_SIZE`, PHP `PHP_UPLOAD_MAX_FILESIZE`/`PHP_POST_MAX_SIZE` ≥ `MEDIA_MAX_VIDEO_SIZE_KB` (100 MB по подразбиране). |
| Ресурси · Resources (4 GB) | `PHP_FPM_MAX_CHILDREN=8`, `MYSQL_INNODB_BUFFER_POOL_SIZE=512M`, `VARNISH_SIZE=512m` (кешът е в паметта; сървър с 8 GB · the cache lives in memory; an 8 GB server), `REDIS_MAXMEMORY=128mb`. |

---

## Приложение: ниво на изолация на MySQL · Appendix: the MySQL isolation level (SEC-5b)

* Всяка сесия на приложението работи на **READ COMMITTED** — `'isolation_level' => 'READ COMMITTED'` във `config/database.php` (връзките `mysql` и `mariadb`); Laravel изпраща `SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED` при всяко свързване и повторно свързване. Не е променлива на средата нарочно: от нея зависи коректността. **Сървърът не се пипа** (глобалното ниво си остава REPEATABLE READ; други клиенти, напр. `mysqldump --single-transaction`, не се засягат). · Every app session runs at **READ COMMITTED**, set per connection in `config/database.php`; Laravel sends it on every connect and reconnect. Not an env value on purpose. The server's global level is left alone.
* **Защо · Why:** приложението заключва ред и после брои/решава («lock, then read»). При REPEATABLE READ обикновено четене след заключването вижда снимката от ПЪРВОТО четене в транзакцията, т.е. отпреди заключването: две едновременни поръчки можеха да използват код за еднократна употреба два пъти (rights review 2026-12-11, F2). При READ COMMITTED всяко четене вижда последните потвърдени данни. Там, където се решават пари или лимити, решаващите четения са и заключващи (или заключването е първата заявка). · The app locks a row, then counts and decides. At REPEATABLE READ a plain read after the lock still sees the snapshot of the transaction's first read; at READ COMMITTED every read sees the latest committed data. Where money or limits are decided the deciding reads are also locking reads, or the lock is the first statement.
* **binlog_format трябва да е ROW (или MIXED) · binlog_format must be ROW (or MIXED).** InnoDB отказва запис при READ COMMITTED с `binlog_format=STATEMENT`, когато binlog е включен. MySQL 8.4 по подразбиране е `ROW` (и binlog е включен), а `docker-compose.yml` не го променя — **не добавяйте `--binlog-format=STATEMENT`**. Проверка · Check: `docker exec "$DB" sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -e "SELECT @@binlog_format, @@log_bin"'` → `ROW 1`.
* **Изключение · The exception:** две транзакции разчитат на gap заключванията на REPEATABLE READ и си го искат сами, само за себе си (`App\Support\Database\RepeatableRead`): изтриването в каталога (`CatalogDeletion`, catalog-domain-design.md §3.19.5) и блокирането на клиент (`OrderBlockService::block`). · Two transactions rely on REPEATABLE READ's gap locks and ask for it for themselves only.
* **След deploy · After a deploy:** контейнерите `queue` и `scheduler` се стартират наново с новия образ, така че и те свързват с READ COMMITTED. Работник, стартиран преди промяната (локално: услугата `easyco-queue-worker`), пази старата си връзка до рестарт. · The queue and scheduler containers restart with the new image; a worker started before the change keeps its old session until restarted.

---

## Приложение: HTTPS зад proxy · Appendix: HTTPS behind the proxy (COUR-DEV-HTTPS)

TLS се прекратява в proxy-то (Coolify/Traefik); приложението получава обикновена `http` заявка. · TLS ends at the proxy (Coolify/Traefik); the app receives a plain `http` request.

| Променлива · Variable | Задължително · Required | Какво прави · What it does |
|---|---|---|
| `APP_URL=https://<домейн>` | да · yes | **Единственото правило за схемата:** когато започва с `https://`, всеки генериран URL е `https` (админските стилове, скриптът на Livewire, favicon), независимо от заглавията на proxy-то (`App\Http\UrlScheme`, извиква се от `AppServiceProvider::boot`). Без име на домейн в кода. · **The one rule for the scheme:** when it starts with `https://` every generated URL is https (the admin stylesheets, Livewire's script, the favicon), whatever the proxy headers say. No host is named in the code. |
| `TRUSTED_PROXIES=<IP/CIDR списък>` | да · yes | Мрежите на proxy-тата (`10.0.0.0/8,172.16.0.0/12,192.168.0.0/16`). За реалния IP на клиента (поръчки, лимити). **`*` се игнорира умишлено** (`TrustedProxyList`): не го слагайте и не разчитайте на него за схемата. · The proxies' networks. For the real client IP (orders, limits). **`*` is ignored on purpose**: do not set it and do not rely on it for the scheme. |
| `STOREFRONT_SEARCH=true` | по желание · optional | Включва търсенето в хедъра (`config/storefront.php`). · Turns the header search on. |
| `ASSET_URL` | не · no | **Не се чете** (в `config/app.php` няма `asset_url`). Не помага срещу `http://` адреси; правилото по-горе го прави. · **Not read** (`config/app.php` has no `asset_url`). It does not help against `http://` URLs; the rule above does. |

**`config:cache` / `optimize` се пуска при СТАРТ на контейнера, не при build на образа** (`docker/entrypoint.sh`: `php artisan optimize` след `migrate`). Кешираната конфигурация зашива `APP_URL` и всички `env()`; build-ът няма сървърните променливи. След промяна на променлива: рестарт на контейнера (не ръчно `config:clear`). · **`config:cache` / `optimize` runs at container START, not at image build** (`docker/entrypoint.sh`: `php artisan optimize` after `migrate`). The cached config bakes in `APP_URL` and every `env()`; the build does not have the server's variables. After changing a variable: restart the container (not a manual `config:clear`).

---

## Приложение: защита от ботове и режим на сигурност (P8d) · Appendix: bot protection and the security mode (P8d)

| Променлива · Variable / команда · command | Ефект · Effect |
|---|---|
| `SECURITY_MODE=log\|block` (по подразбиране · default **`log`**) | Единственият превключвател на всяко **ново блокиращо** правило на приложението (заключване на админ входа, honeypot полетата). В `log` правилото само записва какво **би** блокирало; в `block` блокира. Старите лимити (филтри, търсене, API, собственият лимит на Filament) **не** зависят от него. · The ONE switch of every new blocking rule of the app (admin-login lockout, honeypots). `log` only logs what it WOULD block; `block` blocks. The older limiters do not depend on it. |
| **Безопасен режим · Safe mode** | Ако правило пречи на истински потребители: `SECURITY_MODE=log` в Coolify → redeploy (или `php artisan config:clear` + рестарт на `app`). Нищо друго не се пипа. · If a rule gets in real users' way: set `SECURITY_MODE=log` in Coolify and redeploy (or `config:clear` + restart `app`). Nothing else to touch. |
| `php artisan security:bot-challenge off\|filters\|misses` | Записва «Усилена защита от ботове» (същата настройка като полето в админа: Настройки → Сигурност, само собственик) и я праща към кеш слоя веднага. · Stores the same setting as the admin field (Settings → Security, owner only) and pushes it to the cache layer at once. |
| `security:push-bot-challenge` (планиран · scheduled, всяка минута · every minute) | Праща записаната стойност към кеш слоя (Varnish я забравя при рестарт). Днес е **празна операция** (`NullBotChallengeSwitch`); истинската връзка идва с P8c. · Pushes the stored value to the cache layer. Today a no-op (`NullBotChallengeSwitch`); the real Varnish switch arrives in P8c. |
| `/__ec/trap` | Капан URL: логва IP + user agent, отговаря със страницата 404, не се кешира, `Disallow` в robots.txt. Баненето е работа на CrowdSec (P8c чете access log-а). · Trap URL: logged, answered with the 404, never cached, `Disallow`ed in robots.txt. Banning is CrowdSec's job (P8c reads the access log). |
| `POST /csp-report` | Получава CSP доклади (report-only), най-много 1 ред в лога на (директива, хост) за минута; нищо не се записва в базата. · Receives report-only CSP reports; one log line per (directive, host) per minute; nothing is stored in the database. |

**Какво добавя P8c · What P8c adds:** Varnish VCL (истинският превключвател на проверката за бот, `X-Forwarded-Proto`/HSTS), Anubis, Traefik/CrowdSec правилата (HSTS е в Traefik, не в приложението). · the Varnish VCL (the real bot-challenge switch), Anubis, the Traefik / CrowdSec rules (HSTS lives at Traefik, not in the app).

---

## Приложение: кеш на страниците (Varnish, P8c-1) · Appendix: the page cache (Varnish, P8c-1)

**Какво се кешира · What is cached.** Само `GET`/`HEAD` отговори **200 или 301**, които приложението е маркирало с `Cache-Control: public, max-age=0, s-maxage=…` и `xkey` (договорът е в `storefront-cache-contract.md`): начална, продукт, категория, марка, сезон, таг, колекция, инфо страници, `robots.txt`, sitemap-овете и `/storefront/card-sizes` (60 s). Срок 7 дни (от `s-maxage`), още 1 ден «grace». Никога: 404, 401, отговор със `Set-Cookie`, филтрирани списъци, търсене, `/admin`, `/livewire`, `/api`, `/cart`, `/checkout`, `/order`, `/account`, прегледите. · Only `GET`/`HEAD` answers **200 or 301** that the app marked with `s-maxage` and `xkey`; TTL 7 days, then 1 day of grace. Never a 404, a 401, an answer with `Set-Cookie`, filtered listings, search, the admin, Livewire, the API, cart, checkout, orders, account, previews.

**Какво прави Varnish с заявката · What it does to a request.** Маха бисквитките на кешируемите страници; в адреса оставя само `page`, `per_page`, `sort`, `featured`, `ids` (`utm_*`, `gclid`, `fbclid`, `msclkid` и непознатите се махат от ключа и от заявката към приложението; браузърът си пази пълния адрес). URL над 4096 знака → 414, `Cookie` над 6144 → 431. · Strips cookies on cacheable pages; keeps only the five query names; URL over 4096 → 414, Cookie over 6144 → 431.

### Включване на изчистването (purge) · Switching purging on

1. **Преди** (или заедно с) деплоя на този образ: в Coolify задайте **`CACHE_PURGER=varnish`** (`CACHE_PURGE_URL` само ако не е `http://varnish`, а той е верният за този compose файл). Без това Varnish държи променена страница до 7 дни. · **Before** (or together with) deploying this image set `CACHE_PURGER=varnish` in Coolify.
2. Redeploy на **целия** стек: променливата трябва да стигне до `app`, `queue` и `scheduler` (изчистването се изпраща от опашката). След деплоя `php artisan queue:restart` не е нужен (нов контейнер = нов процес), но ако само сте сменили променливата и рестартирате ръчно, рестартирайте и `queue`. · Redeploy the WHOLE stack: the variable must reach `app`, `queue` and `scheduler` (purges are sent by the queue worker).
3. Изчистването е **меко (soft)**, а старо копие се показва **само докато приложението не отговаря**: докато `app` е здраво, **следващото зареждане след промяна показва промяната**. Ако `app` не отговаря (проба `GET /up` върху отделен backend `health`), Varnish връща последното копие до 1 ден, за да не падне магазинът; проверката никога не отказва заявка. · Purging is **soft**, and an old copy is shown **only while the app does not answer**: with a healthy `app` the **next load after an edit shows the change**; during an outage Varnish serves the last copy for up to 1 day.

### Проверка · How to check

* `curl -sI https://<домейн>/ | grep -i -E 'x-cache|age'` — `X-Cache: MISS` (първо зареждане), после `X-Cache: HIT` и `Age: <секунди>`. `X-Cache` има на **всеки** отговор (и 429/414/405); `HIT` = от кеша (и остаряло копие, докато се опреснява), `MISS` = от приложението или не се кешира. `Age` е на колко секунди е копието. · `X-Cache` is on EVERY answer; `Age` = how old the copy is.
* Промяна на продукт в админа → презаредете страницата му: **следващото зареждане** показва промяната (`X-Cache: MISS`, `Age: 0`), после `HIT`. Ако след минута е още старо — изчистването не работи: `CACHE_PURGER` не е `varnish` или опашката не работи (`php artisan queue:failed`, таблица `jobs`); или Varnish смята `app` за болно (следващата точка). · Edit a product → reload: the NEXT load shows it.
* **Здраве на приложението · App health:** `docker compose exec varnish varnishadm backend.list` (в Coolify: терминал на услугата `varnish`) показва два реда: `default` (без проверка, през него минава **всяка** заявка) и **`health`** (проверката `GET /up` на всеки 5 s; през него не минава нищо). Редът `health` трябва да каже **`healthy`**. `sick` значи само «приложението не отговаря»: тогава е позволено старо копие на кеширана страница (до 1 ден); **никога не значи 503** — `/cart`, `/checkout`, `/admin` и всяка заявка извън кеша си отиват към приложението както винаги (при претоварване са бавни, не отказани). Ако `health` е `sick`, а сайтът работи, проверката е сбъркана: сайтът не страда, но след промяна може да се види старо копие до 1 ден; пишете ми. · Two rows: `default` (no probe, ALL fetches) and `health` (the probe, never used to fetch). `health` must say `healthy`. `sick` only means «the app is not answering», which allows an old copy of a cached page (up to 1 day); it NEVER means a 503: cart, checkout, admin and every cache miss still go to the app (slow under load, never refused by Varnish).
* Филтриран списък, търсене, `/cart`: винаги `MISS`. · Filtered listing, search, `/cart`: always `MISS`.
* Ограниченията (429 + `Retry-After`) се настройват с `VARNISH_LIMIT_*` (виж `.env.docker.example`; стойностите са **предпазливи заместители**, настройват се в P8e). Невалидна стойност (не цяло число ≥ 1) спира контейнера със съобщение в лога. · Limits are placeholders, tuned in P8e; a bad value stops the container with a clear log line.

### Аварийно изчистване на всичко · Emergency: flush everything

**Няма artisan команда за това** (P8b няма такава). Кешът е в паметта: **рестартът на услугата `varnish`** (Coolify → Restart на `varnish`, или `docker compose restart varnish`) го изпразва напълно. Следващите заявки са `MISS`, докато кешът се напълни; приложението поема натоварването, затова не го правете в най-натоварения час. · There is no artisan command for this. The cache is in memory: restarting the `varnish` service empties it.

### Сайт с парола (staging) · Site password (staging)

`EASYCO_BASIC_AUTH_*` продължава да работи: хедърът `Authorization` е част от ключа в кеша, така че страница, показана на човек с паролата, не се връща на човек без нея (той получава 401 от приложението; 401 не се кешира). · The `Authorization` header is part of the cache key.

**Къде е настроена · Where it is set.** Само от две променливи, `EASYCO_BASIC_AUTH_USER` и `EASYCO_BASIC_AUTH_PASSWORD` (`docker-compose.yml`, блок `x-laravel-env` → `config/easyco.php` → `App\Http\Middleware\SiteBasicAuth`). Няма htpasswd файл и няма `auth_basic` в `docker/nginx/default.conf.template`: отговорът `401` с `WWW-Authenticate: Basic realm="Restricted"` е на **приложението**, минал през nginx (затова в хедърите се вижда `server: nginx`). Без двете променливи (production) нищо не се променя. · Only these two variables; no htpasswd file and no `auth_basic` in the nginx template: the `401` with `Basic realm="Restricted"` is the APP's, passed through nginx (hence `server: nginx` in its headers). Without them (production) nothing changes.

**Какво е защитено · What is protected.** Всичко, което минава през PHP: страниците, `/storefront/*` (размерите на картите), `/api/*` (количка, оферта, поръчка), админът (след паролата на сайта има и свой вход). Отворен е само `/up`. Файловете, които nginx сервира директно (`public/build`, снимките), не минават през PHP и не са защитени; в тях няма лични данни. · Everything that goes through PHP: pages, `/storefront/*` (card sizes), `/api/*` (cart, quote, checkout), the admin (which keeps its own login behind it). Only `/up` is open. Files nginx serves directly (`public/build`, images) never reach PHP and are not protected; they hold no private data.

**Заявките от скриптовете трябва да пращат `Authorization` · Script requests must send `Authorization`.** Страницата се зарежда, защото браузърът праща паролата; `fetch` с `credentials: 'omit'` **не** я праща и получава `401` с празно тяло (така размерите на картите не се показаха на dev). Затова всички `fetch` на витрината ползват `credentials: 'same-origin'` (CARD-fix-1; `tests/Feature/Storefront/StorefrontFetchCredentialsTest.php` пази правилото). Нов скрипт: никога `'omit'`. · The page loads because the browser sends the password; a `fetch` with `credentials: 'omit'` does NOT, and gets an empty `401` (that is why the card sizes were missing on dev). Every storefront `fetch` therefore uses `credentials: 'same-origin'`; a new script must never use `'omit'`.

**Кешът · The cache.** `same-origin` праща и бисквитките, но за кешируемите пътища (`/storefront/card-sizes` също) Varnish ги маха преди ключа и преди приложението (`rules.vcl`, `unset req.http.Cookie`), така че публичен сайт без парола кешира както преди: един обект, без бисквитка в ключа, без сесия (маршрутът няма сесия). Със парола заявката носи `Authorization`, който е част от ключа (`vcl_hash`): отделен обект, без да засяга публичния. `docker/varnish/tests/cardsizes_credentials.vtc` пази и двата случая. · Cookies are removed by Varnish before the key and the app, so a public site without a password caches exactly as before (one object, no cookie in the key, no session); behind the password the `Authorization` header gives the request its own key.

### Реалният IP на клиента · The client's real IP

Varnish сам дописва адреса, от който е извикан (външния proxy), в `X-Forwarded-For`, преди да тръгнат правилата. Ограниченията по IP четат записа **вляво от последния** (онзи, който външният proxy, Coolify/Traefik, е дописал: реалния клиент); при един-единствен запис (заявка отвътре) това е адресът на извикващия. Всичко още по-вляво идва от клиента и не се ползва. Същото правило пази `PURGE`: той минава само от вътрешна мрежа **и** само с един запис в `X-Forwarded-For`; през външния proxy записите са поне два → 403. Вярно е само докато единственият път към `varnish` е през този proxy (compose файлът не публикува порт): не добавяйте `ports:` на `varnish` на сървъра. · Varnish itself appends the address it was called from (the outer proxy) to `X-Forwarded-For` before the rules run. The per-IP limits read the entry just LEFT of the right-most one (what Coolify/Traefik appended: the real client); with a single entry (a request from inside the stack) it is the caller. Everything further left is client-supplied and never used. The same rule guards `PURGE`: internal network AND exactly one `X-Forwarded-For` entry; through the outer proxy there are at least two, so 403. True only while the outer proxy is the only way in: do not publish a port of `varnish` on the server.
