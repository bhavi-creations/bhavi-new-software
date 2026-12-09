<?php
require_once __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/finance.php';

$user = require_roles(['admin','manager','client']);
if (!in_array($_SERVER['REQUEST_METHOD'], ['GET','HEAD'], true)) fail(405, 'Method not allowed.');
$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
if (!$id) fail(404, 'Payment image not found.');
$clientView = $user['role'] === 'client';
$image = one('SELECT i.mime_type,i.image_data FROM client_payment_images i
    JOIN client_payments p ON p.id=i.payment_id JOIN clients c ON c.id=p.client_id
    WHERE i.payment_id=? AND p.deleted_at IS NULL AND c.deleted_at IS NULL'.($clientView ? ' AND c.is_active=1 AND c.user_id=?' : ''),
    $clientView ? [$id,$user['id']] : [$id]);
$extension = PAYMENT_IMAGE_TYPES[$image['mime_type'] ?? ''] ?? null;
if (!$extension) fail(404, 'Payment image not found.');
header('Content-Type: '.$image['mime_type']);
header('Content-Disposition: inline; filename="payment-image.'.$extension.'"');
header('Content-Length: '.strlen($image['image_data']));
if ($_SERVER['REQUEST_METHOD'] === 'GET') echo $image['image_data'];
