# Third-Party Licenses & Attribution

This repository includes or bundles the following third-party open-source software, fonts, icons, and emoji assets. All are compatible with the project's **GNU AGPL-3.0-only** license (see [`LICENSE`](LICENSE)).

Backend PHP packages declared in [`backend/composer.json`](backend/composer.json) are installed separately via Composer under their respective open-source licenses (MIT, BSD-2-Clause, BSD-3-Clause, Apache-2.0, and LGPL-2.1-only).

---

## Bundled Assets & Media

### Google Noto Animated Emoji (`public_html/static/emoji/*.webp`)
- **Copyright**: Google LLC
- **License**: [Creative Commons Attribution 4.0 International (CC-BY 4.0)](https://creativecommons.org/licenses/by/4.0/)
- **Source**: https://googlefonts.github.io/noto-emoji-animation/

### Open Sans (`public_html/static/fonts/`)
- **Copyright**: Copyright 2020 The Open Sans Project Authors
- **License**: [SIL Open Font License, Version 1.1](public_html/static/fonts/OFL.txt)
- **Source**: https://github.com/googlefonts/opensans

---

## Bundled Frontend Libraries (`public_html/static/`)

| Library | Path | Copyright | License |
|---|---|---|---|
| **Bootstrap 6** | `public_html/static/css/bootstrap.min.css`, `public_html/static/js/bootstrap.bundle.min.js` | Copyright 2011–2026 The Bootstrap Authors | MIT |
| **Bootstrap Icons** | `public_html/static/css/icon/` | Copyright 2019–2026 The Bootstrap Authors | MIT |
| **flag-icons** | `public_html/static/css/flag-icon.min.css`, `public_html/static/im/flags/` | Copyright Panayiotis Lipiridis & contributors | MIT |
| **DOMPurify** | `public_html/static/js/purify.min.js` | Copyright Cure53 & other contributors | Apache-2.0 / MPL-2.0 |
| **Tom Select** | `public_html/static/js/tom-select.*`, `public_html/static/css/tom-select.bootstrap5.min.css` | Copyright Brian Reavis & contributors | Apache-2.0 |
| **GLightbox** | `public_html/static/js/glightbox.min.js`, `public_html/static/css/glightbox.min.css` | Copyright Biati Digital | MIT |
| **autoComplete.js** | `public_html/static/js/autoComplete.min.js` | Copyright Tarek Raafat | Apache-2.0 |
| **Fuse.js** | `public_html/static/js/fuse.min.js` | Copyright Kiro Risk | Apache-2.0 |
| **htmx** | `public_html/static/js/htmx.min.js` | Copyright Big Sky Software | BSD-2-Clause |
| **morphdom** | `public_html/static/js/morphdom.min.js` | Copyright Patrick Steele-Idem | MIT |
| **SortableJS** | `public_html/static/js/Sortable.min.js` | Copyright AllRubaXa & contributors | MIT |
| **uPlot** | `public_html/static/js/uPlot.iife.min.js`, `public_html/static/css/uPlot.min.css` | Copyright Leon Sorokin | MIT |
| **Google Workbox** | `public_html/static/js/workbox/` | Copyright Google LLC | MIT |

---

## Vendored PHP Code

### `Rhilip\Bencode` (`backend/app/Torrent/Bencode.php`)
- **Copyright**: Rhilip
- **License**: MIT
