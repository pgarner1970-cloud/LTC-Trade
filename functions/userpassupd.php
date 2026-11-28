<?php
// Legacy shared OTP password update is retired. Do not accept old reset codes.
header('Cache-Control: no-store, private');
header('Content-Type: application/json; charset=utf-8');
http_response_code(410);
echo json_encode(['success' => false, 'message' => 'Password reset is temporarily unavailable. Contact LTC.']);
exit;
