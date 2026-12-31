<?php
// Alarmbalk onder het menu, voor wie ingelogd is. Leeg zolang er geen alarm is.
if (!empty($_SESSION['gebruiker_id'])) { ?>
    <div id="alarm-wrap"></div>
    <script src="alarm.js"></script>
<?php } ?>
