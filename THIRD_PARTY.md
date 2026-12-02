# Componentes de terceros

Código escrito por otros e incluido (vendorizado) en este repositorio. Cada componente conserva su
propia licencia; la autoridad es el archivo de licencia o la cabecera que se nombra aquí. Las
versiones y las licencias se leen de los propios archivos; «not stated» significa que el archivo
incluido no la declara.

| Componente | Versión | Licencia | Path |
|---|---|---|---|
| Flot (con el complemento de tiempo) | 0.8.3 (parche de Issabel) | MIT (cabecera) | `modules/dashboard/themes/default/js/2_jquery.flot.js`, `modules/dashboard/themes/default/js/3_jquery.flot.time.js` |
| Raphael (Dmitry Baranovskiy and Sencha Labs) | 2.1.4 | MIT (cabecera) | `modules/dashboard/themes/default/js/4_raphael-2.1.4.min.js` |
| JustGage (Bojan Djuricic) | 1.1.0 | MIT (npm `justgage@1.1.0`; `LICENSE` original en `justgage.LICENSE.txt` junto al archivo) | `modules/dashboard/themes/default/js/5_justgage-1.1.0.min.js` |
| jQuery Filestyle (Markus Vinicius da Silva Lima) | 1.5.1 (parche de Issabel) | MIT (cabecera) | `modules/backup_restore/themes/default/js/jquery-filestyle.min.js`, `modules/backup_restore/themes/default/css/jquery-filestyle.css` |
| Facebox | 1.2 | MIT (cabecera) | `modules/backup_restore/themes/default/js/jquery1.facebox.js`, `modules/backup_restore/themes/default/css/facebox.css` |
| Código del complemento de Stefan Petre (en el script del módulo de respaldos) | not stated | «Dual licensed under the MIT (MIT-LICENSE.txt) and GPL (GPL-LICENSE.txt) licenses» (cabecera); versión de la GPL no indicada: NOASSERTION; el resto del archivo no tiene aviso | `modules/backup_restore/themes/default/js/jquery2.javascript.js` |

## Notas

- **Licencia original confirmada:** JustGage 1.1.0 es MIT (metadatos de npm de la versión 1.1.0 y el `LICENSE` original, que se incluye junto al script).

## Verificación cruzada

El repositorio no tiene ningún archivo `LICENSE*` ni `COPYING*` aparte del `LICENSE` de la raíz;
`modules/dashboard/themes/default/js/justgage.LICENSE.txt` es la licencia de JustGage.
