

<table width="100%" border="0" cellspacing="0" cellpadding="4" align="center">
    <tr class="letra12">
	<td align="left">
	    <input class="button" type="submit" name="save_new_FTP" value="{$SAVE}">&nbsp;&nbsp;
	    <input class="button" type="submit" name="cancel" value="{$CANCEL}">
	</td>
	<td align="right" nowrap><span class="letra12"><span  class="required">*</span> {$REQUIRED_FIELD}</span></td>
    </tr>
</table>

<div id="table_center" class="tabFormFTP">
    <p class="ftp-hint letra12"><b>{$TITLE}</b></p>
    <div id="home" class="ftp-layout">
        <div id="lef" class="ftp-list">
            <b>{$local.LABEL}:</b>
            <ul id="sortable1" class='droptrue'>
            {foreach from=$local_files item=file}
            <li class='ui-state-default' id='inn_{$file}'><b class='item'>{$file}</b></li>
            {/foreach}
            </ul>
        </div>
        <div id="cen" class="ftp-list">
            <b>{$server_ftp.LABEL}:</b>
            <ul id="sortable2" class='droptrue2'>
            {foreach from=$remote_files item=file}
            <li class='ui-state-default' id='out_{$file}'><b class='item'>{$file}</b></li>
            {/foreach}
            </ul>
        </div>
        <div id="rig" class="ftp-credentials letra12">
            <label><b>{$server.LABEL}: <span class="required">*</span></b>{$server.INPUT}</label>
            <label><b>{$port.LABEL}: <span class="required">*</span></b>{$port.INPUT}</label>
            <label><b>{$user.LABEL}: <span class="required">*</span></b>{$user.INPUT}</label>
            <label><b>{$password.LABEL}: <span class="required">*</span></b>{$password.INPUT}</label>
            <label><b>{$pathServer.LABEL}: <span class="required">*</span></b>{$pathServer.INPUT}</label>
        </div>
    </div>
</div>
