/*
 * Tlania PBX
 * https://github.com/tlaniapbx
 * Based on Issabel 5
 *
 * Modified by Tlania: any .tar backup name is accepted (the server stores it as tlaniabackup-<date>-up.tar)
 * and the upload messages come from the language catalog.
 * Modifications Copyright (c) 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 *
 * SPDX-FileCopyrightText: Issabel Foundation and contributors
 * SPDX-FileCopyrightText: 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

function confirm_upload(obj) {

    var filesize = 0;
    var Sys = {};

    if(navigator.userAgent.indexOf("MSIE")>0){
        Sys.ie=true;
    } else {
        Sys.notid=true;
    }

    if(typeof obj.files[0] == 'undefined') { 
        return false;
    }

    if(Sys.notie){
        filesize = obj.files[0].size;
    } else if(Sys.ie) {
        try {
            obj.select();
            var realpath   = document.selection.createRange().text;
            var fileobject = new ActiveXObject ("Scripting.FileSystemObject");
            var file       = fileobject.GetFile (realpath);
            var filesize   = file.Size;
        } catch(e){
            alert("Please allow ActiveX Scripting File System Object!");
            return false;
        }
    }

    // Los textos llegan traducidos en atributos data-msg-* del campo de archivo (index.php)
    var msg = function(name, fallback) {
        var text = obj.getAttribute ? obj.getAttribute('data-msg-' + name) : null;
        return text ? text : fallback;
    };

    if(typeof obj.files[0].size == 'number') filesize = obj.files[0].size;
    if(filesize > 3072*1024*1024) {
        alert(msg('size', "The maximum allowed backup file size is 3 GB"));
        return false;
    }

    var filename = obj.files[0].name;

    // Cualquier .tar es válido: el servidor guarda con su nombre los respaldos con fecha y los demás como
    // tlaniabackup-<fecha>-up.tar. Los .tgz de FreePBX y los .tar.aes256 de la nube conservan su forma.
    if(!/\.tar$/i.test(filename)
        && filename.match(/(\d{8})-(\d{6})-(\d{10})-(.*).tgz/) === null
        && !/^\d{14}[A-Za-z0-9._-]*\.tar\.aes256$/.test(filename)) {
        alert(msg('name', "Select a backup file (.tar)"));
        return false;
    }

    if (window.confirm(msg('confirm', "Do you want to upload this backup file?"))) {
        var $hiddenInput = $('<input/>',{type:'hidden',name:'uploadbk',value:'uploadbk'});
        $hiddenInput.appendTo("#idformgrid");
        $("form#idformgrid" )
	.attr( "enctype", "multipart/form-data" )
	.attr( "encoding", "multipart/form-data" );
        document.getElementById('idformgrid').submit();
    }
}

