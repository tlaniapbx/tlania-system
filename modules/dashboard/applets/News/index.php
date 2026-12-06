<?php
/*
 * Tlania PBX
 * Open Source IP Telephony and Unified Communications
 * https://github.com/tlaniapbx
 * Based on Issabel 5
 *
 * Modifications Copyright (C) 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 * Modified for Tlania: first modification 2026-11-15, last modification 2026-11-21.
 *
 * SPDX-FileCopyrightText: Copyright (c) 2018 Issabel Foundation
 * SPDX-FileCopyrightText: Copyright (c) 2006 Palosanto Solutions S. A.
 * SPDX-FileCopyrightText: The Initial Developer of the Original Code is PaloSanto Solutions
 * SPDX-FileCopyrightText: 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 * SPDX-License-Identifier: GPL-2.0-only
 */
/* vim: set expandtab tabstop=4 softtabstop=4 shiftwidth=4:
  Codificación: UTF-8
  +----------------------------------------------------------------------+
  | Issabel version 0.5                                                  |
  | http://www.issabel.org                                               |
  +----------------------------------------------------------------------+
  | Copyright (c) 2018 Issabel Foundation                                |
  | Copyright (c) 2006 Palosanto Solutions S. A.                         |
  +----------------------------------------------------------------------+
  | The contents of this file are subject to the General Public License  |
  | (GPL) Version 2 (the "License"); you may not use this file except in |
  | compliance with the License. You may obtain a copy of the License at |
  | http://www.opensource.org/licenses/gpl-license.php                   |
  |                                                                      |
  | Software distributed under the License is distributed on an "AS IS"  |
  | basis, WITHOUT WARRANTY OF ANY KIND, either express or implied. See  |
  | the License for the specific language governing rights and           |
  | limitations under the License.                                       |
  +----------------------------------------------------------------------+
  | The Initial Developer of the Original Code is PaloSanto Solutions    |
  +----------------------------------------------------------------------+
*/
// SimplePie (php-simplepie) es opcional: sin él el applet degrada
if (stream_resolve_include_path('php-simplepie/autoloader.php') !== FALSE)
    require_once 'php-simplepie/autoloader.php';
elseif (stream_resolve_include_path('php-simplepie/simplepie.inc') !== FALSE)
    require_once 'php-simplepie/simplepie.inc';

/* Feed del applet: clave tlania_news_channel de settings.db. Vacía o ausente = feed por
 * defecto (las versiones publicadas del proyecto); "off" = applet desactivado. Se descarga en
 * el servidor con un límite de NEWS_FEED_TIMEOUT segundos y queda en caché NEWS_FEED_CACHE
 * segundos, de modo que sin acceso a Internet el dashboard no se cuelga. */
define('NEWS_FEED_DEFAULT', 'https://github.com/tlaniapbx/tlania-distro/releases.atom');
define('NEWS_RELEASES_PAGE', 'https://github.com/tlaniapbx/tlania-distro/releases');
define('NEWS_FEED_TIMEOUT', 3);
define('NEWS_FEED_CACHE', 3600);

class Applet_News
{
    /**
     * URL del feed configurado, NEWS_FEED_DEFAULT si no hay ninguno, o NULL si está
     * desactivado ("off"). Las versiones anteriores guardaban un feed de los servidores del proyecto original:
     * ese valor se borra una vez para seguir el feed por defecto.
     */
    static function feedUrl($pDB)
    {
        $channel = trim((string)get_key_settings($pDB, 'tlania_news_channel'));
        if (strcasecmp($channel, 'off') == 0) return NULL;
        $host = strtolower((string)parse_url($channel, PHP_URL_HOST));
        if ($channel != '' && preg_match('/(^|\.)issabel\.(org|com)$/', $host)) {
            set_key_settings($pDB, 'tlania_news_channel', '');
            $channel = '';
        }
        return ($channel == '') ? NEWS_FEED_DEFAULT : $channel;
    }

	function handleJSON_getContent($smarty, $module_name, $appletlist)
    {
        /* Se cierra la sesión para quitar el candado sobre la sesión y permitir
         * que otras operaciones ajax puedan funcionar. */
        session_commit();
        $json = new Services_JSON();
        $local_templates_dir = dirname($_SERVER['SCRIPT_FILENAME'])."/modules/$module_name/applets/News/tpl";

        global $arrConf;
        $pDB = new paloDB($arrConf['tlania_dsn']['settings']);
        $channel = self::feedUrl($pDB);
        if (is_null($channel)) {
            $smarty->assign(array(
                'WEBSITE'   =>  '',
                'NO_NEWS'   =>  _tr('News feed disabled'),
                'NEWS_LIST' =>  array(),
            ));
            Header('Content-Type: application/json');
            return $json->encode(array(
                'status'    =>  'success',
                'message'   =>  '(no message)',
                'html'      =>  $smarty->fetch("$local_templates_dir/rssfeed.tpl"),
            ));
        }
        if (!preg_match('|^https?://|i', $channel)) {
            Header('Content-Type: application/json');
            return $json->encode(array(
                'status'    =>  'error',
                'message'   =>  _tr('Invalid news feed URL'),
            ));
        }
        if (!class_exists('SimplePie')) {
            /* Sin el paquete recomendado libphp-simplepie (instalación sin paquetes recomendados) no se
             * puede leer el feed: en lugar de un aviso de error, el applet ofrece el enlace a
             * las versiones publicadas (o al feed configurado por el administrador). */
            $smarty->assign(array(
                'WEBSITE'   =>  '',
                'NO_NEWS'   =>  _tr('See the published Tlania releases'),
                'NEWS_LINK' =>  ($channel == NEWS_FEED_DEFAULT) ? NEWS_RELEASES_PAGE : $channel,
                'NEWS_LIST' =>  array(),
            ));
            Header('Content-Type: application/json');
            return $json->encode(array(
                'status'    =>  'success',
                'message'   =>  '(no message)',
                'html'      =>  $smarty->fetch("$local_templates_dir/rssfeed.tpl"),
            ));
        }
        $infoRSS = new SimplePie();

        $respuesta = array(
            'status'    =>  'success',
            'message'   =>  '(no message)',
        );

        $cachedir = '/tmp/rss-cache';
        $infoRSS->set_feed_url($channel);
        $infoRSS->set_timeout(NEWS_FEED_TIMEOUT);
        $infoRSS->enable_order_by_date(TRUE);
        $infoRSS->set_output_encoding('UTF-8');
        $infoRSS->enable_cache(TRUE);
        $infoRSS->set_cache_duration(NEWS_FEED_CACHE);
        $infoRSS->set_cache_location($cachedir);
        if (!is_dir($cachedir) && ! @mkdir($cachedir)) {
            $infoRSS->enable_cache(FALSE);
        }
        $infoRSS->init();
        $infoRSS->handle_content_type(); //This method ensures that the SimplePie-enabled page is being served with the correct mime-type and character encoding HTTP headers

        $sError = $infoRSS->error();
        if (is_array($sError)) $sError = implode(' ', $sError);
        $items = $infoRSS->get_items();
        if ((string)$sError != '' && empty($items)) {
            // sin red, DNS o feed caído: error inmediato (límite de NEWS_FEED_TIMEOUT s)
            $respuesta['status'] = 'error';
            $respuesta['message'] = _tr('Could not get web server information. You may not have internet access or the web server is down');
        } else {
            $news = array();

            // Formato de fecha y hora
            foreach ((array)$items as $item) {
                $news[] = array(
                    'title'       =>  $item->get_title(),
                    'link'        =>  $item->get_link(),
                    'date_format' =>  date('Y.m.d', (int)$item->get_date('U')),
                );
            }

            $smarty->assign(array(
                'WEBSITE'   =>  (string)$infoRSS->get_link(),
                'NO_NEWS'   =>  _tr('No News to display'),
                'NEWS_LIST' =>  array_slice($news, 0, 7),
            ));
            $respuesta['html'] = $smarty->fetch("$local_templates_dir/rssfeed.tpl");
        }

        Header('Content-Type: application/json');
        return $json->encode($respuesta);
    }
}
