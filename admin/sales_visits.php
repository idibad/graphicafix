<?php
// Field Visits has been merged into the unified Field Visits & Response Unit page.
// Redirect while preserving query parameters (e.g. ?log=1, ?highlight=123, ?tab=scheduled).
$qs = $_SERVER['QUERY_STRING'] ?? '';
$target = 'sales_response_unit.php' . ($qs !== '' ? '?' . $qs : '');
header('Location: ' . $target, true, 302);
exit;
