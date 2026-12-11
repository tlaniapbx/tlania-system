{literal}
<script type="text/javascript">
// importación de un respaldo de Issabel 5: el análisis y la importación corren desacoplados; se consulta su estado
/* Como en backup.tpl, el servidor web puede no responder mientras la importación reinicia los servicios: las
 * respuestas fallidas se reintentan, pero solo IMPORT_POLL_MAX_FAILURES veces seguidas. */
var IMPORT_POLL_MAX_FAILURES = 60;
var importPollFailures = 0;
function importStatusFailed()
{
    var box = document.getElementById('import_status');
    if (!box) return;
    importPollFailures++;
    if (importPollFailures >= IMPORT_POLL_MAX_FAILURES) {
        box.textContent = box.getAttribute('data-lost-message') || '';
        return;
    }
    setTimeout(pollImportStatus, 5000);
}
function pollImportStatus()
{
    var box = document.getElementById('import_status');
    // sin URL de estado (inicio rechazado) no hay nada que consultar: se conserva el motivo
    if (!box || !box.getAttribute('data-status-url')) return;
    var xhr = new XMLHttpRequest();
    xhr.open('GET', box.getAttribute('data-status-url'), true);
    xhr.onload = function () {
        var r = null;
        try { r = JSON.parse(xhr.responseText); } catch (e) { r = null; }
        if (xhr.status != 200 || !r || typeof r.message != 'string' || r.state == 'unknown') {
            importStatusFailed();
            return;
        }
        importPollFailures = 0;
        box.textContent = r.message;
        box.className = 'import-status import-' + r.state;
        var report = document.getElementById('import_report');
        if (report && typeof r.output == 'string') {
            // el informe llega escapado desde el servidor
            report.innerHTML = r.output;
            report.style.display = r.output.length ? 'block' : 'none';
            report.scrollTop = report.scrollHeight;
        }
        var form = document.getElementById('import_confirm');
        var mine = (r.file == box.getAttribute('data-file'));
        if (form) form.style.display = (r.ready && mine) ? 'block' : 'none';
        if (r.state == 'ok' || r.state == 'failed' || r.state == 'none') return;
        setTimeout(pollImportStatus, 5000);
    };
    xhr.onerror = function () { importStatusFailed(); };
    xhr.send();
}
if (document.readyState == 'loading') {
    document.addEventListener('DOMContentLoaded', function () { setTimeout(pollImportStatus, 2000); });
} else {
    setTimeout(pollImportStatus, 2000);
}
</script>
<style type="text/css">
.import-status { margin: 8px 0; font-weight: bold; }
.import-ok { color: #2e7d32; }
.import-failed { color: #c62828; }
#import_report { display: none; max-height: 420px; overflow: auto; white-space: pre-wrap; font-family: monospace;
    font-size: 11px; border: 1px solid #ccc; padding: 6px; background: #fafafa; }
#import_confirm { display: none; margin: 10px 0; }
</style>
{/literal}
<form method="POST" id="import_form">
    <table width="99%" border="0" cellspacing="0" cellpadding="4" align="center">
        <tr>
            <td align="left">{$INTRO}</td>
        </tr>
        <tr>
            <td align="left">
                <div id="import_status" class="import-status" data-file="{$BACKUP_FILE}"
                    data-status-url="{$STATUS_URL|escape:'html'}" data-lost-message="{$LOST_MESSAGE|escape:'html'}">{$IMPORT_MESSAGE}</div>
            </td>
        </tr>
        <tr>
            <td align="left">
                <div id="import_confirm">
                    <label><input type="checkbox" name="keep_admin_password" value="on" checked="checked"> {$LBL_KEEP_ADMIN}</label><br/><br/>
                    {if $REIMPORT}
                    <label><input type="checkbox" name="reimport_confirm" value="yes"> <strong>{$LBL_REIMPORT}</strong></label><br/><br/>
                    {/if}
                    <input class="button" type="submit" name="process_import" value="{$LBL_IMPORT_NOW}"
                        onclick="return confirm(this.getAttribute('data-confirm'));" data-confirm="{$LBL_CONFIRM|escape:'html'}">
                </div>
                <input class="button" type="submit" name="back" value="{$BACK}">
            </td>
        </tr>
        <tr>
            <td align="left"><strong>{$LBL_REPORT}</strong><pre id="import_report"></pre></td>
        </tr>
    </table>
    <input type="hidden" name="backup_file" value="{$BACKUP_FILE}">
</form>
