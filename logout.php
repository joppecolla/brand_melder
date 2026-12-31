<?php
require 'sessie.php';
$_SESSION = [];
session_destroy();
header('Location: login.php?uit=1');
exit;