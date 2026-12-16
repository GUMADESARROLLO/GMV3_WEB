<?php

function getRuta($connect, $CODIGO_RUTA) {    
    $queryGrupo = "SELECT * FROM tbl_grupos_proyectos g WHERE g.VENDEDOR = '".$CODIGO_RUTA."' ";
    $resulGrupo = mysqli_query($connect, $queryGrupo);
    $inforGrupo = mysqli_fetch_array($resulGrupo, MYSQLI_ASSOC);   
    return $inforGrupo['RUTA'];
}

// Descuentos vigentes desde db_gumanet.descuentos (2 consultas, sin importar cuántos clientes).
// - contado     : valor global, se toma el registro vigente más reciente.
// - cancelacion : por cliente, se toma el registro vigente más reciente de cada cod_cliente.
function getDescuentos($connect_gumanet) {
    $descContado = 0;
    $mapCancelacion = [];

    $sql = "SELECT porcentaje FROM descuentos
            WHERE tipo = 'contado' AND vigente_desde < CURDATE() + INTERVAL 1 DAY
            ORDER BY vigente_desde DESC, id DESC LIMIT 1";
    $res = mysqli_query($connect_gumanet, $sql);
    if (!$res) error_log("getDescuentos (contado): " . mysqli_error($connect_gumanet));
    if ($res && $row = mysqli_fetch_assoc($res)) {
        $descContado = (float) $row['porcentaje'];
    }

    // Orden ascendente: al llenar el mapa, el último registro de cada cliente sobrescribe a los anteriores
    $sql = "SELECT cod_cliente, porcentaje FROM descuentos
            WHERE tipo = 'cancelacion' AND cod_cliente IS NOT NULL AND vigente_desde < CURDATE() + INTERVAL 1 DAY
            ORDER BY vigente_desde ASC, id ASC";
    $res = mysqli_query($connect_gumanet, $sql);
    if (!$res) error_log("getDescuentos (cancelacion): " . mysqli_error($connect_gumanet));
    if ($res) {
        while ($row = mysqli_fetch_assoc($res)) {
            $mapCancelacion[trim($row['cod_cliente'])] = (float) $row['porcentaje'];
        }
    }

    return [$descContado, $mapCancelacion];
}

// true si el cliente está en db_gumanet.descuentos_excepciones: aunque tenga
// facturas vencidas, se le aplica igual el descuento por cancelación.
function esExcepcionDescuento($cod_cliente) {
    global $connect_comentario;

    if ($cod_cliente === null || $cod_cliente === '') return false;

    $stmt = mysqli_prepare($connect_comentario, "SELECT 1 FROM descuentos_excepciones WHERE cod_cliente = ? LIMIT 1");
    if (!$stmt) {
        error_log("esExcepcionDescuento: " . mysqli_error($connect_comentario));
        return false;
    }
    mysqli_stmt_bind_param($stmt, 's', $cod_cliente);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_store_result($stmt);
    $existe = mysqli_stmt_num_rows($stmt) > 0;
    mysqli_stmt_close($stmt);

    return $existe;
}

// ── Pedidos (tbl_order) ──────────────────────────────────────────────────────

// status de tbl_order: 0 pendiente, 1 procesado, 2 cancelado (mismo orden que SAC).
function estadoPedido($status) {
    $estados = ['0' => 'Pendiente', '1' => 'Procesado', '2' => 'Cancelado'];
    return $estados[(string) $status] ?? 'Pendiente';
}

// "1,234.56 NIO" / "1234.56" -> "1234.56"
function montoPedido($texto) {
    $limpio = preg_replace('/[^0-9.\-]/', '', str_replace(',', '', (string) $texto));
    return number_format((float) $limpio, 2, '.', '');
}

// order_list como lo arma la app: "[cant;cod;nombre;bonif;subtotal C$],...\n[Subtotal …;IVA …;Total …]"
// Devuelve solo las líneas de artículo; el bloque de totales se descarta.
function lineasPedido($orderList) {
    $lineas = [];
    preg_match_all('/\[([^\[\]]*)\]/', (string) $orderList, $m);
    foreach ($m[1] as $bloque) {
        $campos = explode(';', $bloque);
        if (count($campos) < 5 || stripos(trim($campos[0]), 'Subtotal') === 0) continue;
        $cantidad = trim(array_shift($campos));
        $articulo = trim(array_shift($campos));
        $subtotal = trim(array_pop($campos));
        $bonif    = trim(array_pop($campos));
        $lineas[] = [
            'cantidad'    => (int) $cantidad,
            'articulo'    => $articulo,
            'descripcion' => trim(implode(';', $campos)),   // el nombre podría traer ';'
            'bonificado'  => $bonif,
            'subtotal'    => montoPedido($subtotal),
        ];
    }
    return $lineas;
}

function dd(...$args) {
    foreach ($args as $var) {
        var_dump($var);
    }
    die;
}
