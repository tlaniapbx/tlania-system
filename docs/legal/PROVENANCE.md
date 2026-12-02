# Procedencia - tlania-system

Este documento no constituye asesoría legal. Registra de dónde proviene `tlania-system` para poder
rastrear la cadena de licencias. Los valores desconocidos se escriben `NOASSERTION`; ninguno se
supone.

| Dato | Valor | Evidencia |
|---|---|---|
| Repositorio de Tlania | https://github.com/tlaniapbx/tlania-system | — |
| Proyecto original (upstream) | https://github.com/IssabelFoundation/system | Remoto `upstream` de git, confirmado con `git remote -v` |
| Rama del upstream | NOASSERTION | No se puede obtener sin conexión; no hay referencias upstream descargadas |
| Commit del punto de bifurcación | NOASSERTION | El historial se reescribió una vez con filter-repo |
| Primer commit local | 2017-05-19 | `git log --reverse` (solo orientativo; el historial se reescribió) |
| Licencia original (por evidencia) | Por el texto de las cabeceras: los encabezados «General Public License (GPL) Version 2» de Elastix/Issabel son `GPL-2.0-only`; los componentes incluidos conservan sus propias licencias (véase `THIRD_PARTY.md`). Archivos sin aviso: NOASSERTION. | Cabeceras de los archivos; `NOTICE`; `REUSE.toml` |
| Linaje | Elastix (PaloSanto Solutions S.A.), luego Issabel (Issabel Foundation), luego Tlania | `NOTICE` |

## Cambios de Tlania

Cambio de marca, empaquetado de Debian 13, traducciones al español, eliminación de componentes sin licencia, correcciones de seguridad y pruebas (según el registro de git), de la autoría de Evert Daniel Romero Garrido <tlaniapbx@gmail.com>; cada archivo modificado indica sus fechas de modificación en su propia cabecera.

## Notas

La cadena de origen es Elastix (PaloSanto Solutions S.A.), luego Issabel y luego Tlania PBX. Las
licencias sin determinar se registran en `reports/license-audit/unresolved-licenses.csv` del
repositorio [tlania-distro](https://github.com/tlaniapbx/tlania-distro); los archivos asignados a
`LicenseRef-Tlania-Unresolved` en `REUSE.toml` forman parte de ese registro. Evidencia y puntos
abiertos: `COPYRIGHT.md`, `REUSE.toml`, `NOTICE` y `THIRD_PARTY.md`.
