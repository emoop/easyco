# Акаунти на клиентите: сигурност и имейли · Customer accounts: security and mails (ACC-1)

Само API; страниците са на ACC-3 (`/account/verify`, `/account/reset`, `/account/email/confirm`, `/account/login`, `/account/forgot`). · API only; the pages belong to ACC-3.

## 1. Правила · Rules

* **Регистрация · Registration** `POST /api/account/register`: винаги `202` със същото тяло и в `Timebox`, за нов, потвърден и непотвърден имейл. Не влиза в акаунта. Нов → непотвърден акаунт + писмо за потвърждение; потвърден → писмо «вече имате акаунт»; непотвърден → паролата се заменя + ново писмо за потвърждение. До 3 писма/час на адрес. · Always `202`, same body, inside a `Timebox`; never logs in.
* **Потвърждение · Verification** `POST /api/account/verify {id, expires, signature}` (24 ч): потвърждава и вдига hook `account.verified` (само първия път), отговор `200` с текст — **НЕ влиза в акаунта** (връзката доказва пощата, не е вход: регистрацията сменя паролата на непотвърден акаунт, а който кликне първи не бива да попада в чужда парола); вече потвърден → същото `200`, без промяна; иначе общо `422`. `POST /api/account/verify/resend` → винаги `202`, до 3/час на адрес. · Signed 24 h link.
* **Вход · Login**: грешен имейл или парола → едно и също `401` в `Timebox`; вярна парола, непотвърден акаунт → `403 email_unverified`; `remember` = 30 дни (бисквитката на guard-а). Заключване `LoginLockout` по **scope** (`admin`/`customer`) + имейл + IP, стъпки 5 мин / 30 мин / 24 ч, същото правило `SECURITY_MODE`; писмото-аларма е само за админите. · Same steps as the admin lockout.
* **Сесии · Sessions**: `accounts.session_version` се записва в сесията при вход; `EnsureAccountSessionIsCurrent` (след `auth:customer`) отписва при разлика. Повишава се при нова парола (reset/промяна) и смяна на имейл; `remember_token` се сменя. Сесия без стойност: приема се само при remember-вход или при акаунт с версия 0. · Bumped on password reset/change and email change.
* **Парола · Password** (`PasswordPolicy`): 8–72 **байта**, не е имейлът, не е в `resources/security/common-passwords.txt` (до 10 000 реда). · 8–72 bytes.
* **Забравена парола · Forgot**: `POST /api/account/password/forgot` → винаги `202`; за всеки съществуващ акаунт, и непотвърден (ресетът доказва пощата и я потвърждава, а версията на сесията убива всяка по-ранна сесия); токен в `account_password_reset_tokens` (хеш, 60 мин, един на имейл). `POST /api/account/password/reset` → нова парола, токенът се изтрива, версията расте, писмо «паролата е сменена», потвърждава имейла. `PUT /api/account/password` (влязъл): текущата парола; версията расте, тази сесия остава.
* **Смяна на имейл · Change email**: `POST /api/account/email {current_password, email}` → `202`; връзка към НОВИЯ адрес, известие към СТАРИЯ; имейлът се сменя само при `POST /api/account/email/confirm` (`account_email_changes`, хеш на токена, един на акаунт). Зает адрес → общо `422`.
* **Връзките · Links** (`SignedLink`): HMAC-SHA256 върху `purpose|id|expires|token` с ключ от `APP_KEY` (не са «Laravel signed URL»: подписът не е вързан за един URL, а страницата препраща параметрите към API). · HMAC, not a Laravel signed URL: the storefront page forwards the parameters.
* **Писма · Mails**: `AccountMails` → `SendAccountMailJob` (опашка `mail-transactional`, **криптирана** полезна нагрузка, връзката не влиза в `mail_log` и логовете), шаблони в `resources/mail/{bg,en}/account.*.md`.
* **Чистене · Prune**: `accounts:prune-unverified` (дневно): непотвърдени над 7 дни без поръчка.

## 2. Hooks (само id на акаунта · account id only)

`account.registered`, `account.verified`, `account.password_changed`, `account.email_changed` — след запис, никога парола или токен. · Fired after the write; never a password or token.

Редовете са в таблицата «Hook Reference» на `extensibility-design-and-hooks.md`; `account.registered` вече носи id (беше обектът `Account`). · The four rows are in that Hook Reference table; `account.registered` now carries the id.

## 3. Лимити · Limiters

`password-forgot`, `verify-resend`, `email-change` (5/мин на IP), `account-token` (10/мин на IP: verify, reset, confirm, смяна на парола); плюс бюджет 3/час на имейл в контролерите. Всички отговори на лимит остават общи. · Plus 3/hour per address in the controllers.

`ACCOUNT_TIMEBOX_US` (по подразбиране 500000 µs) трябва да е над един хеш на парола + пускане в опашката; вдигнете го, ако се вдигне `BCRYPT_ROUNDS`. · The timebox must stay above one password hash + the queue push; raise it if `BCRYPT_ROUNDS` goes up.

## 4. След деплой · After deploy

`php artisan migrate`, `php artisan queue:restart` (нов job), `php artisan optimize:clear`; `npm run build` (махнати `.sf-404` правила).

## 5. Поръчки на клиента · Customer orders (ACC-2)

* **Списък · List** `GET /api/account/orders?page=N` (в `auth:customer`, лимитер `account-read` 60/мин на IP + акаунт): само поръчките на този акаунт, най-новите първо, 20 на страница; всеки ред: `number`, `placed_at` (ISO 8601), `status` + `status_label`, `total` (форматирана) + `total_minor` + `currency`, `items_count`. Заявките са константни (страница, брой, една групирана за бройките). · Only this account's orders, newest first.
* **Детайл · Detail** `GET /api/account/orders/{number}`: същите данни като страницата «поръчката е приета» и писмото (`OrderReceivedReader`, не е копиран), плюс статус, единични цени и номер на пратката ако има. Чужда поръчка, гост поръчка и несъществуващ номер → **едно и също `404`**. Никога: бележки на персонала, история/одит, флагове за блокиране, IP, user agent, вътрешни id-та освен `number`, себестойности. · Same facts as the received page and the confirmation mail; another account's, a guest and an unknown order are the same 404.
* **Прикачване на гост поръчки · Attaching guest orders**: поръчка с `account_id IS NULL` и `email_key` (имейлът без интервали, с малки букви) = имейла на акаунта става на акаунта — при първото потвърждаване на имейла (линк или reset), при потвърдена смяна на имейл (само НОВИЯТ адрес), при гост поръчка с имейла на потвърден акаунт и с `php artisan accounts:attach-guest-orders {--account=}` (идемпотентна, печата само бройки). Само потвърден, неизтрит акаунт; поръчка на друг акаунт никога не се мести; на парчета по 200; грешката се логва (без имейл) и не става 500. Hook `account.orders_attached (accountId, count)` само при `count > 0`. · Verified, non-deleted accounts only; an order of another account never moves.
* **Мека проверка на сесията · Soft session check**: `EnsureAccountSessionIsCurrent::class.':soft'` стои първо на всеки маршрут извън `auth:customer`, който чете guard-а (register, login, `POST /addresses`, количката, checkout, оферта за доставка): остаряла сесия се изключва за заявката и тя продължава **като гост** (без `401`). Строгият режим на `auth:customer` е непроменен. · A stale session continues as a guest.

## 6. Адресна книга · Address book (ACC-2b)

* `DELETE /api/addresses/{id}` (204) и `POST /api/addresses/{id}/default` (идемпотентно), в `auth:customer` със строга проверка на сесията; лимитер `account-address` 30/мин на IP + акаунт (също на `PUT /api/addresses/{id}`). Чужд или несъществуващ id → **едно и също `404`**. · Delete and set-default; the same 404 for another account's and an unknown id.
* **Един подразбиращ се адрес в базата**: `addresses.default_marker` (1 или NULL) + `UNIQUE(account_id, default_marker)`. Адрес до врата, запазен от checkout или от профила, става подразбиращ се само ако акаунтът няма подразбиращ се адрес до врата; никога не измества съществуващ. При изтриване на подразбиращия най-скоро обновеният (после по-големият id) поема, без адреси — няма. Списъкът връща `is_default` и го слага първи. · At most one default per account, enforced by the unique index; a new street address takes it only when there is none.
* **Само адреси до врата** (CHK-PP-2/3): офис или автомат не се пазят в адресната книга и няма запомнен пункт. `POST` / `PUT /api/addresses` с `pickup_point` → `422`; checkout с `address_id` на стар такъв ред → `422` на `address_id`. `php artisan addresses:clean-book [--apply]` (по подразбиране само проба) изтрива старите редове на акаунтите и задава липсващ подразбиращ се адрес. · The book holds street addresses only.
* **Таван 20** запазени адреса на акаунт: `POST /api/addresses` над него → `422` с ключ `address_limit`. Checkout никога не се блокира: над тавана не записва нов ред, а поръчката остава със своя снимка и `address_id = NULL`. Напечатан адрес, равен след нормализация (trim, регистър, интервали) на запазен, се преизползва (обновява се `updated_at`); поръчката тогава взима изписването на запазения ред (съвпадението пренебрегва само регистър и интервали). · Checkout never fails on the book; a reused address means the order snapshot takes the saved row's spelling (the match ignores case and spaces only).
* Поръчката пази собствено копие на адреса; изтриването само нулира `orders.address_id` (`ON DELETE SET NULL`). · Deleting never changes an order's snapshot.
* **Отворени · Open items:** гост checkout-ите създават редове в `addresses` с `account_id = NULL`; срокът им на съхранение е част от ACC-4. · Retention of guest address rows belongs to ACC-4.
