<link rel="stylesheet" media="screen" type="text/css" href="modules/{$module_name}/applets/TelephonyHardware/tpl/css/styles.css" />
<div class='tabFormTable'>
{foreach from=$telephonycards item=cardinfo}
<div class='services'>{$cardinfo.index}.-&nbsp;{$cardinfo.card|escape:html} ({$cardinfo.vendor|escape:html})</div>
{foreachelse}
<br /><div align='center' style='color:red;'><strong>{$LABEL_CARD_NOT_FOUND}</strong></div>
{/foreach}
</div>
