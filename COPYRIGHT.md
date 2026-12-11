# Copyright

Este documento no constituye asesoría legal ni una certificación de cumplimiento legal. Los datos
provienen de las cabeceras de los archivos, de `NOTICE`, de `THIRD_PARTY.md` y del historial de git;
los valores desconocidos se escriben `NOASSERTION`.

Tlania PBX es un proyecto independiente de código abierto basado en Issabel 5. Los avisos de
copyright originales se conservan sin cambios en cada archivo (el origen de este repositorio está
descrito en `docs/legal/PROVENANCE.md`). El titular del crédito de Tlania es Evert Daniel Romero
Garrido <tlaniapbx@gmail.com>; se registra solo para modificaciones propias verificadas o para
archivos originales, nunca para código de origen externo (*upstream*).

## Titulares por componente

| Componente | Titulares | Base |
|---|---|---|
| Código original heredado | PaloSanto Solutions S.A. (Elastix), desde 2006; Issabel Foundation and contributors, desde 2017; los autores individuales nombrados en las cabeceras de los archivos | «Copyright (c) 2006 Palosanto Solutions S. A.» en las cabeceras heredadas; líneas por archivo como «Copyright (c) 2017 Issabel Foundation»; los avisos de cada autor se conservan sin cambios |
| Modificaciones de Tlania y archivos escritos por primera vez por Tlania | Evert Daniel Romero Garrido <tlaniapbx@gmail.com> | Se indica por archivo como «2026 Evert Daniel Romero Garrido»; nunca reemplaza a un titular original |
| Archivos escritos solo por el autor de Tlania, sin aviso de licencia (62 archivos) | Evert Daniel Romero Garrido <tlaniapbx@gmail.com> | La línea de copyright está en `REUSE.toml` y la licencia es `LicenseRef-Tlania-Unresolved` |
| Archivos con autoría heredada o mixta y sin aviso (293 archivos, sobre todo `.hlp`, `.tpl`, `.sql`, scripts e imágenes) | NOASSERTION | Sin aviso por archivo |

## Original y trabajo de Tlania

- Los avisos por archivo y `NOTICE` son los que prevalecen; este documento solo los resume. Política: `tlania-distro/docs/legal/COPYRIGHT-POLICY.md`.
- Los titulares originales se conservan y nunca se reemplazan.

| Dónde está la información | Archivos |
|---|---|
| Etiquetas SPDX en la cabecera del archivo | 61 |
| `REUSE.toml`, texto de encabezado heredado de Elastix/Issabel («General Public License (GPL) Version 2», `GPL-2.0-only`) | 307 |
| `REUSE.toml`, otros grupos (de terceros, sin determinar) | véase `REUSE.toml` |

- Los avisos de copyright, los autores, los titulares y los avisos de licencia originales se conservan sin cambios; no se quitó ni se reemplazó ninguno.
- El crédito de Tlania se añade solo para modificaciones verificadas o archivos originales, nunca para código heredado.
- El texto de la cabecera de cada archivo determina su licencia; las etiquetas de `LICENSE`, `NOTICE`, `README.md` y `debian/copyright` no la sustituyen.
- Los componentes de terceros conservan sus propios titulares y licencias (ver `THIRD_PARTY.md`).

## Componentes de terceros incluidos

Detalles, versiones y licencias: `THIRD_PARTY.md`.

- Flot con el complemento de tiempo (IOLA y Ole Laursen, 2007-2014), MIT.
- Raphael 2.1.4 (Dmitry Baranovskiy y Sencha Labs, 2008-2012), MIT.
- JustGage 1.1.0 (Bojan Djuricic, 2012-2015), MIT.
- jQuery Filestyle 1.5.1 (Markus Vinicius da Silva Lima, 2015), MIT.
- Facebox 1.2 (Chris Wanstrath, 2007-2008), MIT.
- `jquery2.javascript.js` (backup_restore) lleva la cabecera de un complemento de Stefan Petre (2006), pero su contenido es código del módulo del origen: `GPL-2.0-or-later` del origen (decisión E-2).
- `facebox.css` (backup_restore) deriva de facebox.css de github.com/defunkt/facebox (commit e4e7aac): MIT (decisión E-1).

## Archivos sin licencia determinada

Los archivos sin cabecera de licencia se asignan en `REUSE.toml` a `LicenseRef-Tlania-Unresolved`:
la licencia no está determinada y ese marcador no concede ninguna licencia. El registro de casos
pendientes está en `reports/license-audit/unresolved-licenses.csv`, en el repositorio
[tlania-distro](https://github.com/tlaniapbx/tlania-distro).

El logotipo y el arte de `docs/images/` no tienen licencia ni autor documentados: el titular
declarado es Evert Daniel Romero Garrido y la licencia no está determinada.

La distribución Tlania deriva de Issabel (Issabel Foundation and contributors), que a su vez deriva
de Elastix (PaloSanto Solutions S.A.); issabelPBX deriva de FreePBX 2.x. El linaje se conserva en
`NOTICE`. El nombre y el logotipo de Tlania, como marca, no están licenciados por la concesión de
derechos de autor.

## Medios

Los iconos de los módulos y las capturas de la ayuda (arte heredado de Issabel/Elastix) no tienen ninguna declaración de licencia: NOASSERTION. Véase `tlania-distro/docs/legal/MEDIA-LICENSE-COMPLIANCE.md`.

## `tests/fixtures/issabel5/asterisk.sql` (resuelto)

El archivo de datos de prueba imita el volcado de base de datos de un respaldo de la interfaz de Issabel 5, de modo que la prueba de restauración pueda ejercitar la migración de nombres. Su estructura de tablas y los identificadores de los ajustes (palabras clave, valores, opciones) son la interfaz funcional que la restauración debe respetar, con valores sintéticos. Los textos descriptivos que antes contenía (nombres de ajustes, descripciones, categorías y mensajes de notificación) provenían de IssabelPBX y FreePBX; se reemplazaron por redacción propia de Tlania en un commit aparte, y la salida de la prueba de restauración es idéntica antes y después. El archivo lleva ahora la cabecera de Tlania con `GPL-2.0-or-later`. Si la mera estructura de tablas y los identificadores son expresión protegible es una cuestión legal: esta conclusión es técnica y está señalada para revisión legal.
