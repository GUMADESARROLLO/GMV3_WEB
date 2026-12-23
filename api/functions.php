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

// ── Catálogo de artículos (get_recent / get_detalle_otc) ───────────────────

// Corta la petición con 401 si el APP_KEY no coincide con el del .env.
function validarAppKey($env) {
    if (($_GET['APP_KEY'] ?? null) !== $env['APP_KEY']) {
        header('HTTP/1.1 401 Unauthorized');
        echo json_encode(['error' => 'Unauthorized']);
        exit();
    }
}

// Fila de tbl_grupos_proyectos del vendedor (RUTA, GRUPO, ...) o null.
function getGrupoRuta($connect, $vendedor) {
    $vendedor = mysqli_real_escape_string($connect, (string) $vendedor);
    $res = mysqli_query($connect, "SELECT * FROM tbl_grupos_proyectos g WHERE g.VENDEDOR = '".$vendedor."' ");
    return $res ? mysqli_fetch_array($res, MYSQLI_ASSOC) : null;
}

// [sku => imagen] de tbl_product (si un sku se repite, gana el primero).
function mapImagenes($connect) {
    $map = [];
    $res = mysqli_query($connect, "SELECT product_sku,product_image FROM tbl_product");
    while ($res && $row = mysqli_fetch_assoc($res)) {
        if (!isset($map[$row['product_sku']])) $map[$row['product_sku']] = $row['product_image'];
    }
    return $map;
}

// [clave => valor] a partir de filas; si la clave se repite, gana la primera (igual que array_search).
function mapPrimero(array $filas, $clave, $valor) {
    $map = [];
    foreach ($filas as $f) {
        if (!isset($map[$f[$clave]])) $map[$f[$clave]] = $f[$valor];
    }
    return $map;
}

// Días de hoy a la fecha de vencimiento (negativo = ya venció, null = sin fecha).
// "Hoy" es el de Nicaragua: con la zona del servidor (UTC) cambiaría de día a las 6 p. m.
function diasParaVencer($fecha) {
    if (!$fecha instanceof DateTimeInterface) return null;
    $utc = new DateTimeZone('UTC');
    $hoy = new DateTime('now', new DateTimeZone('America/Managua'));
    return (int) (new DateTime($hoy->format('Y-m-d'), $utc))
        ->diff(new DateTime($fecha->format('Y-m-d'), $utc))->format('%r%a');
}

// Texto listo para mostrar: "Venc. 03/2028 · 423 días · 14.1 meses" (meses de 30 días).
// Vacío si el artículo no tiene fecha.
function textoVencimiento($fecha) {
    $dias = diasParaVencer($fecha);
    if ($dias === null) return '';
    $mes = $fecha->format('m/Y');
    if ($dias === 0) return "Venc. $mes · hoy";
    $n     = abs($dias);
    $meses = round($n / 30, 1);
    $texto = number_format($n) . ($n === 1 ? ' día' : ' días');
    if ($n >= 30) $texto .= " · $meses " . ($meses == 1 ? 'mes' : 'meses');
    return $dias > 0 ? "Venc. $mes · $texto" : "Venció $mes · hace $texto";
}

// HTML que la app muestra como descripción del producto con la fecha de vencimiento.
function htmlVencimiento($fecha) {
    return '
                <!DOCTYPE html>
                    <html>
                    <head>
                        <style type="text/css">
                        .alert-box {
                            color:#555;
                            border-radius:10px;
                            font-family:Tahoma,Geneva,Arial,sans-serif;font-size:18px;
                            padding:10px 36px;
                            margin:10px;
                        }
                        .alert-box span {
                            font-weight:bold;
                            text-transform:uppercase;
                        }
                        .error {
                            border:3px solid #f5aca6;
                        }
                        </style>
                    </head>
                    <body>
                        <div class="alert-box error">Fecha de Venc.: '.$fecha.'</div>
                    </body>
                </html>';
}

// Producto con la estructura que espera la app. $fila es la fila de la vista de artículos
// (ARTICULO, DESCRIPCION, UNIDAD_MEDIDA, CALIFICATIVO, LABORATORIO); $d trae lo que varía.
function armarProducto(array $fila, array $d) {
    return array(
        'product_id'            => $fila['ARTICULO'],
        'product_name'          => strtoupper($fila['DESCRIPCION']),
        'category_id'           => "20",
        'category_name'         => "Medicina",
        'product_price'         => number_format((float) $d['precio'],2,'.',''),
        'product_status'        => "Available",
        'product_image'         => $d['imagen'],
        'product_description'   => $d['descripcion'],
        'product_quantity'      => str_replace(',', '', number_format((float) $d['existencia'],2)),
        'currency_id'           => "105",
        'tax'                   => "0",
        'currency_code'         => "NIO",
        'currency_name'         => "Nicaraguan cordoba oro",
        'product_bonificado'    => $d['bonificado'],
        'product_lotes'         => "  :0:N/D",
        'product_und'           => $fila['UNIDAD_MEDIDA'],
        'CALIFICATIVO'          => $fila['CALIFICATIVO'],
        'ISPROMO'               => "N:C$ 00.00:" . $d['ruta'],
        'LAB'                   => $fila['LABORATORIO'],
        'isUnLock'              => $d['unlock'],
        'ListaPrecio'           => $d['lista_precio'],
        'ListaGrupo'            => $d['lista_grupo'],
        'Vencimiento'           => $d['Vencimiento'] ?? false,
        'Dias_vencimiento'      => $d['dias_vencimiento'] ?? null,
        'Texto_vencimiento'     => $d['texto_vencimiento'] ?? '',
    );
}

function responderJson($data) {
    header('Content-Type: application/json; charset=utf-8');
    echo str_replace('\\/', '/', json_encode($data));
}

function dd(...$args) {
    foreach ($args as $var) {
        var_dump($var);
    }
    die;
}
