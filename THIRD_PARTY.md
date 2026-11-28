# Third-party components

Code written by others and bundled (vendored) in this repository. Each component keeps its own
license; the license file or header named here is the authority. Versions and licenses are read
from the files themselves; "not stated" means the bundled file does not say it.

| Component | Version | License | Path |
|---|---|---|---|
| Flot (with the time plugin) | 0.8.3 (Issabel patch) | MIT (header) | `modules/dashboard/themes/default/js/2_jquery.flot.js`, `modules/dashboard/themes/default/js/3_jquery.flot.time.js` |
| Raphael (Dmitry Baranovskiy and Sencha Labs) | 2.1.4 | MIT (header) | `modules/dashboard/themes/default/js/4_raphael-2.1.4.min.js` |
| JustGage (Bojan Djuricic) | 1.1.0 | MIT (npm `justgage@1.1.0`; upstream `LICENSE` in `justgage.LICENSE.txt` next to it) | `modules/dashboard/themes/default/js/5_justgage-1.1.0.min.js` |
| jQuery Filestyle (Markus Vinicius da Silva Lima) | 1.5.1 (Issabel patch) | MIT (header) | `modules/backup_restore/themes/default/js/jquery-filestyle.min.js`, `modules/backup_restore/themes/default/css/jquery-filestyle.css` |
| Facebox | 1.2 | MIT (header) | `modules/backup_restore/themes/default/js/jquery1.facebox.js`, `modules/backup_restore/themes/default/css/facebox.css` |
| Stefan Petre plugin code (in the backup module script) | not stated | "Dual licensed under the MIT (MIT-LICENSE.txt) and GPL (GPL-LICENSE.txt) licenses" (header); GPL version not stated: NOASSERTION; the rest of the file has no notice | `modules/backup_restore/themes/default/js/jquery2.javascript.js` |

## Notes for review

- **Upstream license confirmed (T6.11):** JustGage 1.1.0 is MIT (npm metadata of 1.1.0 and the upstream `LICENSE`, which ships next to the script).

## Cross-check

The repository has no `LICENSE*` or `COPYING*` file other than the root `LICENSE`;
`modules/dashboard/themes/default/js/justgage.LICENSE.txt` is the JustGage license.
