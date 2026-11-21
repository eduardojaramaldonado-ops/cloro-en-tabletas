<?php
/*
 * Redirección TEMPORAL (302) - Cloro en Tabletas
 * El pack de 10 kg está oculto mientras se preparan imágenes nuevas; NO está discontinuado.
 * Mientras tanto, quien llegue a esta URL va al pack de 8 kg.
 * Para reactivar la ficha: borrar este archivo y restaurar index.html desde el commit 4cb24e1.
 */
$destino = 'https://cloroentabletas.cl/productos/cloro-en-tabletas-8-kilos/';
$consulta = isset($_SERVER['QUERY_STRING']) ? $_SERVER['QUERY_STRING'] : '';
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Location: ' . $destino . ($consulta !== '' ? '?' . $consulta : ''), true, 302);
exit;
