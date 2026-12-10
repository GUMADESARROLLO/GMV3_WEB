<?php

    $env = parse_ini_file(__DIR__ . '/../.env', false, INI_SCANNER_RAW);
    
    $database   = "db_gumanet";
    $host       = $env['DB_HOST'];
    $user       = $env['DB_USERNAME'];
    $pass       = $env['DB_PASSWORD'];    
    $Port       = $env['DB_PORT'];

    @$connect_comentario = new mysqli($host, $user, $pass, $database, $Port);

    if (!$connect) {
        die ("connection failed: " . mysqli_connect_error());
    } else {
        $connect->set_charset('utf8');
    }

    



?>