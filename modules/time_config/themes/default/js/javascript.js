$(document).ready(function() {
    // El calendario de «Nueva Fecha» lo crea el campo DATE de paloForm (A-14)
    // Solo un cambio de fecha u hora ajusta el reloj (y desactiva NTP); un
    // cambio solo de zona horaria mantiene la sincronización NTP.
    $("input[name='date'], select[name^='ServerDate_']").on('change', function() {
        $('#configurar_hora').val('1');
    });
    setInterval(function() {
    	var browser_date = new Date();
    	var server_date = new Date();
    	server_date.setTime(browser_date.getTime() - serv_msecdiff);
    	$('#SERVER_TIME').text(server_date.toLocaleString());
    }, 500);
});