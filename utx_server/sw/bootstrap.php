<?php

declare(strict_types=1);

// Gemeinsamer Einstieg für HTTP, UDP und Wartung. Keine Ausgabe beim Laden erzeugen.
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/userhandle.php';
require_once __DIR__ . '/Protocol.php';
require_once __DIR__ . '/UserHook.php';
require_once __DIR__ . '/Store.php';
require_once __DIR__ . '/LoggerWire.php';
require_once __DIR__ . '/ServerCommand.php';
require_once __DIR__ . '/Server.php';
