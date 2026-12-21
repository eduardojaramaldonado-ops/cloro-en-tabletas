<?php
/**
 * Formulario de /contacto/: envía el mensaje a contacto@cloroentabletas.cl
 * con Reply-To del visitante, para responderle directamente.
 * Antes guarda una copia en ~/pedidos-cloro/contactos.jsonl, FUERA de public_html,
 * para que el mensaje no se pierda si el correo falla.
 *
 * Compatible con PHP 7.4+. Protecciones: solo POST, tamaño máximo, campo
 * trampa, límite por IP, validación estricta y texto escapado.
 */

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

const DESTINO   = 'contacto@cloroentabletas.cl';
const REMITENTE = 'pedidos@cloroentabletas.cl';   // casilla existente del dominio
const MAX_POR_HORA = 5;
const MOTIVOS = ['Cotización', 'Consulta sobre un producto', 'Estado de mi pedido', 'Ventas por mayor', 'Quiero ser proveedor', 'Otro'];

function responder($codigo, $datos) {
    http_response_code($codigo);
    echo json_encode($datos, JSON_UNESCAPED_UNICODE);
    exit;
}

function linea($valor, $max) {
    $v = is_string($valor) ? trim(preg_replace('/[\r\n\t]+/', ' ', $valor)) : '';
    return mb_substr($v, 0, $max, 'UTF-8');
}

function e($v) {
    return htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
}

// El hosting puede desactivar funciones de PHP (mail, getenv). Llamar a una función
// desactivada corta el script con error 500: por eso se comprueba antes de usarla.
function entorno($nombre) {
    return function_exists('getenv') ? (string) getenv($nombre) : '';
}

function correo($para, $asunto, $cuerpo, $cabeceras, $remitente) {
    if (!function_exists('mail')) return false;
    try {
        return (bool) @mail($para, $asunto, $cuerpo, $cabeceras, '-f' . $remitente);
    } catch (Throwable $t) {
        return false;
    }
}

// Plan B si mail() no está: entrega directa al servidor de correo del dominio, que está en
// esta misma máquina. Solo sirve para casillas @cloroentabletas.cl, que no exigen clave.
// Devuelve '' si el servidor aceptó el mensaje, o el paso y el código donde falló.
function entrega_directa($para, $asunto, $cuerpo, $cabeceras, $remitente) {
    if (!function_exists('stream_socket_client')) return 'sin_sockets';
    $falla = 'conexion';
    foreach (['127.0.0.1', 'cloroentabletas.cl'] as $servidor) {
        $s = null;
        try {
            $s = @stream_socket_client("tcp://$servidor:25", $n, $err, 4);
            if (!$s) continue;
            stream_set_timeout($s, 12);
            $leer = function () use ($s) {
                do { $r = fgets($s, 1000); } while ($r !== false && substr($r, 3, 1) === '-');
                return (int) substr((string) $r, 0, 3);
            };
            $datos = 'Date: ' . date('r') . "\r\nMessage-ID: <" . bin2hex(random_bytes(12)) . "@cloroentabletas.cl>\r\n"
                . "To: <$para>\r\nSubject: $asunto\r\n$cabeceras\r\n\r\n" . preg_replace('/^\./m', '..', $cuerpo);
            $pasos = [
                ['saludo', null, 220],
                ['helo', 'EHLO cloroentabletas.cl', 250],
                ['remitente', "MAIL FROM:<$remitente>", 250],
                ['destino', "RCPT TO:<$para>", 250],
                ['data', 'DATA', 354],
                ['mensaje', $datos . "\r\n.", 250],
            ];
            $falla = '';
            foreach ($pasos as [$paso, $orden, $esperado]) {
                if ($orden !== null) fwrite($s, $orden . "\r\n");
                $codigo = $leer();
                if ($codigo !== $esperado) { $falla = $paso . '_' . $codigo; break; }
            }
            @fwrite($s, "QUIT\r\n");
            @fclose($s);
            if ($falla === '') return '';
        } catch (Throwable $t) {
            $falla = 'error';
            if (is_resource($s)) @fclose($s);
        }
    }
    return $falla;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    responder(405, ['ok' => false, 'error' => 'metodo']);
}

$d = json_decode(file_get_contents('php://input', false, null, 0, 12000), true);
if (!is_array($d)) {
    responder(400, ['ok' => false, 'error' => 'formato']);
}

// Campo trampa: las personas no lo ven, los robots lo rellenan
if (!empty($d['website'])) {
    responder(200, ['ok' => true]);
}

// Límite de envíos por IP
$archivoLimite = sys_get_temp_dir() . '/cloro_contacto_' . md5($_SERVER['REMOTE_ADDR'] ?? 'desconocida') . '.json';
$ahora = time();
$envios = is_file($archivoLimite) ? (json_decode((string) @file_get_contents($archivoLimite), true) ?: []) : [];
$envios = array_values(array_filter($envios, function ($t) use ($ahora) { return $ahora - (int) $t < 3600; }));
if (count($envios) >= MAX_POR_HORA) {
    responder(429, ['ok' => false, 'error' => 'limite']);
}

// Validación
$nombre   = linea($d['nombre'] ?? '', 80);
$email    = linea($d['email'] ?? '', 120);
$telefono = linea($d['telefono'] ?? '', 30);
$motivo   = linea($d['motivo'] ?? '', 40);
$mensaje  = is_string($d['mensaje'] ?? null) ? trim(mb_substr(str_replace("\r", '', $d['mensaje']), 0, 2000, 'UTF-8')) : '';

if ($nombre === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || !in_array($motivo, MOTIVOS, true) || mb_strlen($mensaje, 'UTF-8') < 10) {
    responder(422, ['ok' => false, 'error' => 'datos']);
}

// Copia en el servidor: una línea JSON por mensaje, fuera de public_html.
// Se guarda antes de enviar el correo, para que quede aunque el correo falle.
$copiaOk = false;
$dirCopias = entorno('PEDIDOS_DIR') ?: dirname(__DIR__, 2) . '/pedidos-cloro';
if (is_dir($dirCopias) || @mkdir($dirCopias, 0700, true)) {
    $copiaOk = (bool) @file_put_contents($dirCopias . '/contactos.jsonl', json_encode([
        'fecha'    => (new DateTime('now', new DateTimeZone('America/Santiago')))->format('Y-m-d H:i:s'),
        'motivo'   => $motivo,
        'nombre'   => $nombre,
        'email'    => $email,
        'telefono' => $telefono,
        'mensaje'  => $mensaje,
    ], JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
}

// Contenido
$asunto = 'Contacto web: ' . $motivo . ' - ' . $nombre;
$txt = "Nuevo mensaje desde el formulario de contacto de cloroentabletas.cl\n\n"
    . "Nombre: $nombre\nEmail: $email\n" . ($telefono !== '' ? "Teléfono: $telefono\n" : '')
    . "Motivo: $motivo\n\nMensaje:\n$mensaje\n\n(Responder este correo le escribe directamente a $email)";
$html = '<!DOCTYPE html><html lang="es"><head><meta charset="UTF-8"></head><body style="margin:0;background:#f1f5f9;font-family:Arial,Helvetica,sans-serif;color:#0a3a5f">'
    . '<div style="max-width:600px;margin:0 auto;padding:24px 16px">'
    . '<div style="background:#0a78c2;color:#fff;padding:18px 22px;border-radius:12px 12px 0 0;font-weight:800;font-size:18px">Cloro en Tabletas · Contacto web</div>'
    . '<div style="background:#fff;padding:24px 22px;border-radius:0 0 12px 12px;font-size:14px;line-height:1.6">'
    . '<p style="margin:0 0 4px"><strong>Nombre:</strong> ' . e($nombre) . '</p>'
    . '<p style="margin:0 0 4px"><strong>Email:</strong> ' . e($email) . '</p>'
    . ($telefono !== '' ? '<p style="margin:0 0 4px"><strong>Teléfono:</strong> ' . e($telefono) . '</p>' : '')
    . '<p style="margin:0 0 14px"><strong>Motivo:</strong> ' . e($motivo) . '</p>'
    . '<div style="background:#f1f5f9;border-radius:10px;padding:14px 16px;white-space:pre-wrap">' . e($mensaje) . '</div>'
    . '<p style="font-size:13px;color:#6b7280;margin-top:16px">Responder este correo le escribe directamente a ' . e($email) . '.</p>'
    . '</div></div></body></html>';

// Envío
$limite = 'b' . bin2hex(random_bytes(8));
$cabeceras = implode("\r\n", [
    'From: ' . mb_encode_mimeheader('Cloro en Tabletas (web)', 'UTF-8') . ' <' . REMITENTE . '>',
    'Reply-To: ' . $email,
    'MIME-Version: 1.0',
    'Content-Type: multipart/alternative; boundary="' . $limite . '"',
    'X-Mailer: cloroentabletas.cl',
]);
$cuerpo = "--$limite\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
    . chunk_split(base64_encode($txt))
    . "--$limite\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
    . chunk_split(base64_encode($html))
    . "--$limite--\r\n";
$asuntoCodificado = mb_encode_mimeheader($asunto, 'UTF-8', 'B');

// Prueba local: si existe la variable, el correo se guarda en un archivo en vez de enviarse
$volcado = entorno('PEDIDOS_MAIL_DUMP');
if ($volcado) {
    $ok = (bool) file_put_contents(rtrim($volcado, '/\\') . '/contacto.eml', "To: " . DESTINO . "\r\nSubject: $asuntoCodificado\r\n$cabeceras\r\n\r\n$cuerpo");
} else {
    $ok = correo(DESTINO, $asuntoCodificado, $cuerpo, $cabeceras, REMITENTE);
    if (!$ok) {
        $falla = entrega_directa(DESTINO, $asuntoCodificado, $cuerpo, $cabeceras, REMITENTE);
        $ok = $falla === '';
    }
}

$envios[] = $ahora;
@file_put_contents($archivoLimite, json_encode($envios));

responder($ok || $copiaOk ? 200 : 500, ['ok' => $ok || $copiaOk, 'correo' => $ok, 'copia' => $copiaOk, 'falla' => $falla ?? '']);
