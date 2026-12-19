<?php

// Test endpoint: tests/run.sh copies it into the test container only, it is never part of the image.
// Compresses the request body with lzma.php, so test_qr.py can decompress it with liblzma.
// Anywhere else, for example in tests/ copied to a hosting, it does nothing.
if (!is_file(__DIR__ . '/lzma.php')) {
	http_response_code(404);
	exit;
}
require __DIR__ . '/lzma.php';
header('Content-Type: application/octet-stream');
echo lzma_compress(file_get_contents('php://input'));
