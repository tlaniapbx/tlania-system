<?php
require_once "libs/paloSantoForm.class.php";

function _moduleContent(&$smarty, $module_name)
{
    //include module files
    require_once "modules/$module_name/configs/default.conf.php";

    load_language_module($module_name);

    //global variables
    global $arrConf;
    global $arrConfModule;
    $arrConf = array_merge($arrConf,$arrConfModule);

    //ruta de la carpeta de plantillas personalizadas
    $base_dir = dirname($_SERVER['SCRIPT_FILENAME']);
    $templates_dir = (isset($arrConf['templates_dir'])) ? $arrConf['templates_dir'] : 'themes';
    $local_templates_dir = "$base_dir/modules/$module_name/".$templates_dir.'/'.$arrConf['theme'];
    
    include_once "modules/$module_name/libs/pingCommand.php";

    $frame_url = "";
    $sSend = (string)($_POST['send'] ?? '');
    $sField = ($sSend == 'tracepath') ? 'tracert_hostname' : 'ping_hostname';
    if (in_array($sSend, array('ping', 'tracepath')) && isset($_POST[$sField])) {
        $hostname = ping_validate_host((string)$_POST[$sField]);
        if (is_null($hostname)) {
            $smarty->assign("mb_title", _tr("ERROR"));
            $smarty->assign("mb_message", _tr("Invalid host"));
        } else {
            // URL relativa: el marco lo sirve el mismo host y esquema
            $frame_url = "modules/ping/generate.php?".http_build_query(array('send' => $sSend, 'hostname' => $hostname));
        }
    }
    $smarty->assign("frame_url", $frame_url);

    $default_host="www.issabel.org";

    if(isset($_POST['ping_hostname'])) {
        $ping_hostname=trim((string)$_POST['ping_hostname']);    
    }else{    
        $ping_hostname="$default_host";
    }
     $smarty->assign("ping_hostname", $ping_hostname);
     
    if(isset($_POST['tracert_hostname'])) {
        $tracert_hostname=trim((string)$_POST['tracert_hostname']);    
    }else{    
        $tracert_hostname="$default_host";
    }
    $smarty->assign("tracert_hostname", $tracert_hostname);
    
    $content = $smarty->fetch("$local_templates_dir/new.tpl");
    
    return $content;
    
}
