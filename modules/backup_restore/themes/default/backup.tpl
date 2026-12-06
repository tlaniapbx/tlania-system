
{literal}
<script type="text/javascript">

function ChequearTodos(chkbox)
{
    for (var i=0;i < document.getElementById("backup_form").elements.length;i++)
    {
        var elemento = document.getElementById("backup_form").elements[i];
        if (elemento.type == "checkbox")
        {
            if(!elemento.disabled)
                elemento.checked = chkbox.checked
        }
    }
}
function ChequearTabla(chkbox, id)
{
    //Si desmarco el checkbox desmarcar all options global
    if(!chkbox.checked)
        document.getElementById('backup_total').checked = chkbox.checked;

    var arr_chk = document.getElementById(id).getElementsByTagName("INPUT");
    for(var i=0; i<arr_chk.length; i++)
    {
        if(!arr_chk[i].disabled)
            arr_chk[i].checked = chkbox.checked;
    }
}
function VerificarCheck(chkbox, id)
{
    if(!chkbox.checked)
    {
        //Descarmar all options de la tabla
        document.getElementById(id).checked = chkbox.checked;
        //Desmarcar la opción global "todas"
        document.getElementById('backup_total').checked = chkbox.checked;
    }
}
function popup_dif(content_popup)
{
	var ancho = 800;
        var alto = 110;
	var winiz = (screen.width-ancho)/2;
	var winal = (screen.height-alto)/2;	
	my_window = window.open(content_popup,"my_window","width="+ancho+",height="+alto+",top="+winal+",left="+winiz+",location=no,status=no,resizable=no,scrollbars=no,fullscreen=no,toolbar=no,directories=no");
        my_window.document.close();
}
// una restauración se ejecuta desacoplada de la petición web; se consulta su estado hasta que termina
/* El servidor web puede no estar disponible por un momento mientras se reinician los servicios, por lo que las
 * respuestas fallidas se reintentan, pero solo RESTORE_POLL_MAX_FAILURES veces seguidas (una sesión expirada
 * responde con la página de inicio de sesión, no con JSON); después la página lo indica en lugar de sondear sin fin. */
var RESTORE_POLL_MAX_FAILURES = 36;
var restorePollFailures = 0;
function restoreStatusFailed()
{
    var box = document.getElementById('restore_status');
    if (!box) return;
    restorePollFailures++;
    if (restorePollFailures >= RESTORE_POLL_MAX_FAILURES) {
        box.textContent = box.getAttribute('data-lost-message') || '';
        return;
    }
    setTimeout(pollRestoreStatus, 5000);
}
function pollRestoreStatus()
{
    var box = document.getElementById('restore_status');
    if (!box) return;
    var xhr = new XMLHttpRequest();
    xhr.open('GET', box.getAttribute('data-status-url'), true);
    xhr.onload = function () {
        var r = null;
        try { r = JSON.parse(xhr.responseText); } catch (e) { r = null; }
        if (xhr.status != 200 || !r || typeof r.message != 'string' || r.state == 'unknown') {
            restoreStatusFailed();
            return;
        }
        restorePollFailures = 0;
        box.innerHTML = r.message;
        if (r.state == 'ok' || r.state == 'failed' || r.state == 'none') return;
        setTimeout(pollRestoreStatus, 5000);
    };
    xhr.onerror = function () { restoreStatusFailed(); };
    xhr.send();
}
if (document.readyState == 'loading') {
    document.addEventListener('DOMContentLoaded', function () { setTimeout(pollRestoreStatus, 3000); });
} else {
    setTimeout(pollRestoreStatus, 3000);
}
</script>
{/literal}
<form method="POST" enctype="multipart/form-data" id="backup_form">
    <table width="99%" border="0" cellspacing="0" cellpadding="0" align="center">
        <tr>
            <td>
                <table width="100%" cellpadding="4" cellspacing="0" border="0">
                    <tr>
                        <td align="left">{$ERROR_MSG}</td>
                    </tr>
                    <tr>
                        <td align="left">
                            <input class="button" type="submit" name="process" value="{$PROCESS}">
                            <input class="button" type="submit" name="back" value="{$BACK}">
                        </td>
                    </tr>
                    <tr>
                        <td>{$WARNING}</td>
                    </tr>
                </table>
            </td>
        </tr>
        <tr>
            <td>
                <div class="backup-all"><INPUT type="checkbox" name="backup_total" id="backup_total" onClick="ChequearTodos(this);"> <label for="backup_total"><strong>{$LBL_TODOS}</strong></label></div>
                <div class="backup-grid">
                    <!-- ********** E N D   P O I N T ************ -->
                    <div class="backup-box">
                        <table id="table_endpoint" class="backup-options">
                            <tbody>
                                <tr>
                                    <td><legend>{$ENDPOINT}</legend></td>
                                </tr>
                                <tr>
                                    <td><INPUT type="checkbox" name="backup_endpoint" id="backup_endpoint" onClick="ChequearTabla(this, 'table_endpoint');"> <label for="backup_endpoint"><strong>{$TODO_ENDPOINT}</strong></label></td>
                                </tr>
                                {foreach key=key item=item from=$backup_endpoint}
                                <tr>
                                    <td><INPUT type="checkbox" {$item.disable} name="{$key}" id="{$key}" value="{$key}" onClick="VerificarCheck(this, 'backup_endpoint');" {$item.check}> <span {if !empty($item.disable)}style="text-decoration: line-through"{/if}>{$item.desc}&nbsp;{$item.msg}</span></td>
                                </tr>
                                {/foreach}
                            </tbody>
                        </table>
                    </div>
                    <!-- ********** F A X ************ -->
                    <div class="backup-box">
                        <table id="table_fax" class="backup-options">
                            <tbody>
                                <tr>
                                    <td><legend>{$FAX}</legend></td>
                                </tr>
                                <tr>
                                    <td><INPUT type="checkbox" name="backup_fax" id="backup_fax" onClick="ChequearTabla(this, 'table_fax');"> <label for="backup_fax"><strong>{$TODO_FAX}</strong></label></td>
                                </tr>
                                {foreach key=key item=item from=$backup_fax}
                                <tr>
                                    <td><INPUT type="checkbox" {$item.disable} name="{$key}" id="{$key}" value="{$key}" onClick="VerificarCheck(this, 'backup_fax');" {$item.check}> <span {if !empty($item.disable)}style="text-decoration: line-through"{/if}>{$item.desc}&nbsp;{$item.msg}</span></td>
                                </tr>
                                {/foreach}
                            </tbody>
                        </table>
                    </div>
                    <!-- ********** E M A I L ************ -->
                    <div class="backup-box">
                        <table id="table_email" class="backup-options">
                            <tbody>
                                <tr>
                                    <td><legend>{$EMAIL}</legend></td>
                                </tr>
                                <tr>
                                    <td><INPUT type="checkbox" name="backup_email" id="backup_email" onClick="ChequearTabla(this, 'table_email');"> <label for="backup_email"><strong>{$TODO_EMAIL}</strong></label></td>
                                </tr>
                                {foreach key=key item=item from=$backup_email}
                                <tr>
                                    <td><INPUT type="checkbox" {$item.disable} name="{$key}" id="{$key}" value="{$key}" onClick="VerificarCheck(this, 'backup_email');" {$item.check}> <span {if !empty($item.disable)}style="text-decoration: line-through"{/if}>{$item.desc}&nbsp;{$item.msg}</span></td>
                                </tr>
                                {/foreach}
                            </tbody>
                        </table>
                    </div>
                    <!-- ********** A S T E R I X ************ -->
                    <div class="backup-box">
                        <table id="table_asterisk" class="backup-options">
                            <tbody>
                                <tr>
                                    <td><legend>{$ASTERISK}</legend></td>
                                </tr>
                                <tr>
                                    <td><INPUT type="checkbox" name="backup_asterisk" id="backup_asterisk" onClick="ChequearTabla(this, 'table_asterisk');"> <label for="backup_asterisk"><strong>{$TODO_ASTERISK}</strong></label></td>
                                </tr>
                                {foreach key=key item=item from=$backup_asterisk}
                                <tr>
                                    <td><INPUT type="checkbox" {$item.disable} name="{$key}" id="{$key}" value="{$key}" onClick="VerificarCheck(this, 'backup_asterisk');" {$item.check}> <span {if !empty($item.disable)}style="text-decoration: line-through"{/if}>{$item.desc}&nbsp;{$item.msg}</span></td>
                                </tr>
                                {/foreach}
                            </tbody>
                        </table>
                    </div>
                    <!-- ********** O T H E R S ************ -->
                    <div class="backup-box">
                        <table id="table_others" class="backup-options">
                            <tbody>
                                <tr>
                                    <td><legend>{$OTROS}</legend></td>
                                </tr>
                                <tr>
                                    <td><INPUT type="checkbox" name="backup_others" id="backup_others" onClick="ChequearTabla(this, 'table_others');"> <label for="backup_others"><strong>{$TODO_OTROS}</strong></label></td>
                                </tr>
                                {foreach key=key item=item from=$backup_otros}
                                <tr>
                                    <td><INPUT type="checkbox" {$item.disable} name="{$key}" id="{$key}" value="{$key}" onClick="VerificarCheck(this, 'backup_others');" {$item.check}> <span {if !empty($item.disable)}style="text-decoration: line-through"{/if}>{$item.desc}&nbsp;{$item.msg}</span></td>
                                </tr>
                                {/foreach}
                            </tbody>
                        </table>
                    </div>
                    <!-- ********** N E W   O T H E R S ************ -->
                    <div class="backup-box">
                        <table id="table_others_new" class="backup-options">
                            <tbody>
                                <tr>
                                    <td><legend>{$OTROS_NEW}</legend></td>
                                </tr>
                                <tr>
                                    <td><INPUT type="checkbox" name="backup_others_new" id="backup_others_new" onClick="ChequearTabla(this, 'table_others_new');"> <label for="backup_others_new"><strong>{$TODO_OTROS_NEW}</strong></label></td>
                                </tr>
                                {foreach key=key item=item from=$backup_otros_new}
                                <tr>
                                    <td><INPUT type="checkbox" {$item.disable} name="{$key}" id="{$key}" value="{$key}" onClick="VerificarCheck(this, 'backup_others_new');" {$item.check}> <span {if !empty($item.disable)}style="text-decoration: line-through"{/if}>{$item.desc}&nbsp;{$item.msg}</span></td>
                                </tr>
                                {/foreach}
                            </tbody>
                        </table>
                    </div>
                </div>
            </td>
        </tr>
    </table>
    <INPUT type="hidden" name="option_url" id="option_url" value="{$OPTION_URL}">
    <input type='hidden' name='backup_file' value='{$BACKUP_FILE}'></td>
</form>
