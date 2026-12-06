# Third-party notices

EasyCo is released under the MIT licence (`LICENSE`). It uses third-party software under the licences below. This file lists the ones that need a word beyond "MIT / BSD / Apache": a choice between licences, or a licence that travels with a file we ship.

The full per-package list is `composer.lock` (PHP) and `package-lock.json` (JavaScript).

## Used under one licence of several offered

| Package | Offered as | We use it under |
|---|---|---|
| `nette/php-generator` | BSD-3-Clause **or** GPL-2.0-only **or** GPL-3.0-only | **BSD-3-Clause** |
| `nette/schema` | BSD-3-Clause **or** GPL-2.0-only **or** GPL-3.0-only | **BSD-3-Clause** |
| `nette/utils` | BSD-3-Clause **or** GPL-2.0-only **or** GPL-3.0-only | **BSD-3-Clause** |

They are pulled in by `filament/support` and `league/config`. The authors offer a choice; we take BSD-3-Clause and nothing in EasyCo is bound by the GPL.

## Fonts (SIL Open Font License 1.1)

The storefront's selectable fonts come from the `@fontsource` packages and are copied by `scripts/copy-storefront-fonts.mjs` (run by `npm run build` through `prebuild`) into `public/fonts/storefront/<family>/`. The licence text of each family is copied **next to its font files**, as `OFL-LICENSE.txt`:

| Family | Package | Licence | Licence file |
|---|---|---|---|
| Inter | `@fontsource-variable/inter` | OFL-1.1 | `public/fonts/storefront/inter/OFL-LICENSE.txt` |
| Lora | `@fontsource-variable/lora` | OFL-1.1 | `public/fonts/storefront/lora/OFL-LICENSE.txt` |
| Manrope | `@fontsource-variable/manrope` | OFL-1.1 | `public/fonts/storefront/manrope/OFL-LICENSE.txt` |
| Cormorant Garamond | `@fontsource/cormorant-garamond` | OFL-1.1 | `public/fonts/storefront/cormorant/OFL-LICENSE.txt` |
| Montserrat | `@fontsource/montserrat` | OFL-1.1 | `public/fonts/storefront/montserrat/OFL-LICENSE.txt` |

The fonts are not sold on their own and keep their names. If a family is added to the build script, its licence file must be copied beside it the same way.

## Build tools (not shipped)

| Package | Licence | Note |
|---|---|---|
| `lightningcss` | MPL-2.0 | a development build tool; its code is not part of what is deployed |

## Other licences worth knowing

| Package | Licence |
|---|---|
| `chillerlan/php-qrcode` | MIT **or** Apache-2.0 (we use it under MIT) |
| `tslib` | 0BSD |
| `type-fest` | MIT **or** CC0-1.0 |
