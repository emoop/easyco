# AUD — audiences and email lists (design, owner decisions 2026-11-23)

Status: owner decisions A1–A6 taken 2026-11-23. Design only; no code yet. This replaces the loose «lists» wording of ACC-5: AUD-1 below IS the consent/lists/unsubscribe core that ACC-5 was meant to be. Related: `acc-4-gdpr-design.md` (D6 suppression, the `customer.erased` hook, the `privacy.customer.lists` filter), `funnel-map.md` §5, §9 (email, campaigns).

## 1. Owner decisions — do not re-open
**A1. One engine, not one feature per channel.** Lists and segments are defined once; **destinations** (drivers) turn a list into a file or a call. v1 destinations: `csv-email` and `csv-facebook`. The Facebook API connector comes LATER, as its own module.

**A2. Who may be in which audience (owner, 2026-11-23).**
- **Email marketing:** only with a recorded consent (order checkbox with its text and date, double opt-in signup, or a merchant import that records source, date and the consent text/proof). Unsubscribed people never get a mail.
- **Ad audiences (Facebook): no separate ad consent.** The owner's reasoning: today the business works with the pixel, and a person can switch ads off in Facebook. A merchant import always counts. **Customers with orders or an account are eligible.** Always excluded: people in the suppression list (forgotten, D6), people the merchant marked «без реклама» (a per-person flag), and **people who declined cookies/advertising on the site** (owner, 2026-11-23: the storefront has a cookie/ads choice, a person who said no is never put in an audience). The choice is recorded with the order (and with an account) as an `ads` record `granted` | `declined` with its time and source (`cookie_banner` | `checkout`). The LATEST record of a person wins: a later grant lifts an earlier decline, a later decline sticks. **No record at all (an order placed before the banner existed, an import, a guest who never saw it) counts as eligible**, as decided above; `consent_only` mode (below) requires `granted`.
- Implemented as the shop setting `audiences.ads_basis` = `all_customers` (the owner's choice, default) | `consent_only`. It is a switch, not a hard-coded rule, so it can be tightened without code if a legal reading requires it. Architect's note (not legal advice): the website pixel and a customer-list upload are two different processings; the owner confirms the setting with a specialist before the shop opens.

**A3. Membership is computed, not copied.** A list never stores a copy of people that can drift. It is a rule over consent records, orders and the suppression list, evaluated at one point (`AudienceEligibility`), which every destination uses.

**A4. Segments v1 (built-in, no rule builder):** all consenting; bought in the last 90 days; in the last 180 days; total spent above X (setting); no purchase for 12 months. A rule builder comes later, only when needed.

**A5. Destinations v1.**
- `csv-email`: email, first_name, last_name, status, consent_at, source. For an external email service, or as a backup.
- `csv-facebook`: Meta's customer-list format (§3).
- The campaign module (own sending: subscribers with consent, unsubscribe, batches, separate queues) is a later package and reads the same lists.

**A6. What «he is there» means.** For our own mail lists membership is exact. For Facebook, Meta does not tell which people it matched, so the honest state is «included in export X on date». We store it per person per export and show it on the customer page.

## 2. Data model (proposal)
- **`marketing_contacts`**: `id`, `email_key`, `email_hash`, optional `phone_key`, names, `ads_opt_out` (bool), `created_from` (order | account | signup | import), timestamps. One row per email.
- **`marketing_consents`**: `contact_id`, `purpose` (`email` | `ads`), `status` (`email`: `subscribed` | `unsubscribed`; `ads`: `granted` | `declined`), `source`, `text_version`, `proof` (import file name / order id / signup), `at`, `staff_id` (import). History is appended, never rewritten.
- **`audience_lists`**: `id`, `name`, `kind` (`static` | `segment`), `segment_key` / `settings`.
- **`audience_exports`**: `id`, `list_id`, `destination`, `filters`, `row_count`, `staff_id`, `created_at`, `file_path`, `expires_at`; the file lives on the private disk and is deleted after 7 days (the ACC-4c pattern, `PrunePrivacyExports` style).
- **`audience_export_members`**: `export_id`, `contact_id`. Pruned with the retention of the export row. Used for the customer page and the forget log.
- Permission `AUDIENCE_MANAGE` (Administrator by default).

## 3. Facebook CSV (the format)
Keys follow Meta's customer-file schema: `EMAIL`, `PHONE`, `FN`, `LN`, `CT`, `ST`, `ZIP`, `COUNTRY`, `EXTERN_ID`. Normalisation before hashing, from Meta's documentation (checked 2026-11-23):
- Hash every personal value with **SHA256, lowercase hex**; `EXTERN_ID` is not hashed (our opaque id; anything personal sent with it is still hashed).
- `EMAIL`: trim, lowercase. `PHONE`: digits only, no symbols, no leading zeros, with the country code (our `PhoneNumbers::e164()` without the `+`). `FN`/`LN`: lowercase, no punctuation; Meta accepts UTF-8 here but says Roman-alphabet transliteration matches best, so **Cyrillic names are transliterated** (the streamlined Bulgarian system) in the file. `ZIP`: lowercase, no spaces. `COUNTRY`: lowercase ISO 3166-1 alpha-2. `CT`: a–z only. `ST`: lowercase 2-letter code (unused for Bulgaria unless needed).
- Names, city, postcode and country come from the person's latest order (or the account address). Missing values stay empty; a row needs at least an email or a phone.
- The file is hashed by default (personal data stays out of a plain file). **Open check before the AUD-2 prompt:** whether Meta's Ads Manager upload accepts a pre-hashed CSV and which header names it expects; Meta's API reference confirms the key names above, not the CSV upload screen. If it only hashes plain files in the browser, offer a «plain» option with a clear warning and a short retention.
- Every row passes `AudienceEligibility` (A2: not suppressed, not «без реклама», latest `ads` record is not `declined`). Anonymised orders have no key and never appear.
- API later: `POST /{audience}/users` in batches of up to 10 000 with session fields, `DELETE` for removals (by email hash or `EXTERN_ID`); changes can take up to 24 hours; needs the Custom Audience Terms accepted on the ad account. The connector will listen to the engine's events and to `customer.erased`, so «Забрави» removes the person from the audience automatically.

## 4. Interaction with ACC-4
- `privacy.customer.lists` (filter, ACC-4e-1): this package supplies the data. The customer page then lists «Имейл списък „…“: абониран от … (източник)», «Включен в „Facebook клиенти“ (файл от …)».
- `customer.erased` (hook): AUD listens. It writes the action key `audience_exports_included` (export names and dates the person was in) into the forget log, so the merchant knows exactly which Facebook audiences to correct. Until the API connector exists this is the real manual step; the manual-step checkboxes of the log stay.
- After «Забрави» the email is in the suppression list: it disappears from every later export and list.
- The export download follows the ACC-4c rules: private disk, staff-only, no-store, deleted after 7 days; every export is written to `audience_exports` (who, when, how many).

## 5. Packages (one prompt at a time, after ACC-4e)
1. **AUD-1** — core: contacts, consent records (checkout tick recorded with its text and date; the storefront's cookie/ads choice carried to the order and recorded as the `ads` record; double opt-in signup; unsubscribe link and no-store page), `AudienceEligibility`, built-in segments, settings (`audiences.ads_basis`, the spend threshold). No admin UI beyond settings. (This is ACC-5.)
2. **AUD-2** — admin «Маркетинг → Аудитории»: lists and segments, merchant import with proof of consent, `csv-email` and `csv-facebook` exports, the export log; the customer-page card and the `customer.erased` listener. UI shown to the owner first.
3. **AUD-3** — campaign module (own sending) on the same lists.
4. **AUD-4** — Facebook API connector (needs the Meta Business portfolio and a system user; the owner has the accounts).

## 6. Open points
- Meta's CSV upload: hashed file accepted, header names (check before AUD-2).
- Transliteration table for Bulgarian names (use the official streamlined system; decide edge cases in the prompt).
- Exact segment thresholds (X for «над определена сума»).
- Where exactly the cookie/ads choice is read from at checkout (the consent banner's stored choice vs an explicit checkbox in the checkout form): depends on the banner that the storefront cookie work defines; AUD-1 Step 0 finds it. The rule above does not depend on which.
- Whether `ads_opt_out` can also come from the customer (an unsubscribe link in mails could offer «без реклама» too): decide in AUD-1.
- The legal reading of A2 stays with the owner and a specialist; the setting exists so the code does not have to change.
