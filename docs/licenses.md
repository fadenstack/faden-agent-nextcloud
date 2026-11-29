# License review

The app is free software under AGPL-3.0-or-later, from the official Nextcloud app template; `LICENSE` holds the licence
text. Its source code is public at https://github.com/fadenstack/faden-agent-nextcloud, and the panel's settings link to
it (**Source code (AGPL-3.0)**). Nextcloud's own packages keep their terms, AGPL-3.0-or-later or GPL-3.0-or-later; the
GPL 3.0 and the AGPL 3.0 allow their code to be combined (section 13 of each).

The chat is the SDK's `@fadenstack/ui-vue` panel and `@fadenstack/ui-web` stylesheet, used as published npm packages; no
SDK code or stylesheet is copied into the app. The Fadenstack SDK packages (`@fadenstack/*`) are Apache-2.0. Their LICENSE
and NOTICE, including Google's Material Icons attribution for the SDK's icons, ship in `third-party` with the other
production dependencies. `src/styles/nextcloud.css` maps the panel's tokens to Nextcloud themes. PDF.js is Apache-2.0,
Vue is MIT, DOMPurify is MPL-2.0 or Apache-2.0, and ical.js is MPL-2.0: its source is the npm package of the version
the lock file pins.

## What the package carries

- **Licence summaries:** the build writes a `.mjs.license` file next to each JavaScript file. It lists the packages
  bundled into that file, with their versions and licences.
- **Third-party files:** `scripts/package.mjs` copies the licence, notice and copyright files of every production npm
  package in the lock file into `third-party`. `third-party/inventory.txt` lists each of those packages and each PHP
  package with its version and licence. A package that names no licence stops the packaging.
- **Source:** the archive also holds the app's source and build files (`src`, `package.json`, `package-lock.json`,
  `composer.json`, `composer.lock` and the build scripts).

## Audit of 29 Nov 2026: the lock's packages without a licence

The lock file names no licence for 46 of its 368 production npm packages. Each was checked against its own
`package.json` and licence file, at the version the lock pins:

| Licence | Packages |
|---|---|
| MIT (42) | `@jridgewell/resolve-uri`, `@types/estree`, `@types/hast`, `@types/jquery`, `@types/mdast`, `@types/sizzle`, `@types/unist`, `bail`, `clone`, `core-js`, `dequal`, `devlop`, `es-errors`, `escape-string-regexp`, `extend`, `function-bind`, `has-tostringtag`, `hast-util-is-element`, `is-absolute-url`, `is-plain-obj`, `json5`, `mdast-util-find-and-replace`, `mdast-util-newline-to-break`, `micromark-util-character`, `micromark-util-encode`, `micromark-util-sanitize-uri`, `micromark-util-symbol`, `micromark-util-types`, `regenerator-runtime`, `rehype-external-links`, `remark-breaks`, `space-separated-tokens`, `striptags`, `fdir` (under `tinyglobby`), `tributejs`, `trough`, `ts-md5`, `unist-builder`, `unist-util-is`, `unist-util-stringify-position`, `vfile`, `vfile-message` |
| ISC | `@ungap/structured-clone` |
| BSD-3-Clause | `emoji-mart-vue-fast` |
| GPL-3.0-or-later | `@nextcloud/browser-storage` |
| Not installed | `fsevents` 2.3.3 |

- **45 of the 46 name their licence in their own manifest.** The inventory already took it from there.
- **`fsevents` is not installed:** it is the optional macOS file watcher under vite and rollup (build tools). A Linux or
  Windows build does not install it, and no part of it ships in the app. Its inventory line read
  "review package license"; it now reads "not installed (optional, darwin only)".
- **Only 4 of the 46 are in the built JavaScript** (the licence summaries of the build of `0a1359b`):
  `@nextcloud/browser-storage` (GPL-3.0-or-later), and `es-errors`, `function-bind` and `has-tostringtag` (MIT). Each
  has its licence file in `third-party`. The other 42 come with Nextcloud's packages, but the build does not bundle them.
- **Five MIT packages ship no licence file** (the five `micromark-util-*` packages). None of them is in the built app.
- **The whole inventory of that build** (npm and PHP together, 384 lines): MIT 336, GPL-3.0-or-later 13, Apache-2.0 8,
  ISC 6, BSD-3-Clause 6, BSD-2-Clause 5, AGPL-3.0-or-later 4, BlueOak-1.0.0 3, MPL-2.0 1, MPL-2.0 or Apache-2.0 1, and
  the `fsevents` line. There is no other licence.
