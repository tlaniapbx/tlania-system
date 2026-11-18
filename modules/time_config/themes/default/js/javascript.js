$(document).ready(function() {
    $("#datepicker").datepicker({
        changeMonth: true,
        changeYear: true,
        dateFormat:'dd M yy'
    });
    // Only a changed date or time sets the clock (and turns NTP off); a
    // timezone-only change keeps NTP synchronization.
    $("#datepicker, select[name^='ServerDate_']").on('change', function() {
        $('#configurar_hora').val('1');
    });
    setInterval(function() {
    	var browser_date = new Date();
    	var server_date = new Date();
    	server_date.setTime(browser_date.getTime() - serv_msecdiff);
    	$('#SERVER_TIME').text(server_date.toLocaleString());
    }, 500);
});