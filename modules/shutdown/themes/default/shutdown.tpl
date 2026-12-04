<form method="POST" class="shutdown-form">
    <div class="shutdown-options" role="radiogroup">
        <label class="shutdown-option">
            <input type="radio" name="shutdown_mode" value="1">
            <span>{$HALT}</span>
        </label>
        <label class="shutdown-option">
            <input type="radio" name="shutdown_mode" value="2" checked>
            <span>{$REBOOT}</span>
        </label>
    </div>
    <div class="shutdown-actions">
        <input class="button" type="submit" name="submit_accept" value="{$ACCEPT}" onClick="return confirmSubmit('{$CONFIRM_CONTINUE}')">
    </div>
</form>
