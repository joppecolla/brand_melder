<?php
// Geeft door of een melder van deze gebruiker alarm geeft. alarm.js vraagt dit op elke pagina op.
require 'sessie.php';
session_write_close();                         // andere pagina's hoeven hier niet op te wachten
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (empty($_SESSION['gebruiker_id'])) { echo json_encode(['alarm' => []]); exit; }

date_default_timezone_set('Europe/Brussels');
require 'db.php';
require 'toestand.php';

$gebruikerId = (int)$_SESSION['gebruiker_id'];
[, , $alarmMelders] = melderToestanden($pdo, $gebruikerId, mijnMelders($pdo, $gebruikerId));
echo json_encode(['alarm' => $alarmMelders]);
