<?php
    $env = parse_ini_file(__DIR__ . '/../.env', false, INI_SCANNER_RAW);
    //database configuration
    $host       = $env['DB_HOST'];
    $user       = $env['DB_USERNAME'];
    $pass       = $env['DB_PASSWORD'];
    $database   = $env['DB_DATABASE'];
    $Port       = $env['DB_PORT'];

    $connect = new mysqli($host, $user, $pass, $database, $Port);

    if (!$connect) {
        die ("connection failed: " . mysqli_connect_error());
    } else {
        $connect->set_charset('utf8');
    }



?>