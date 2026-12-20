<?php
/**
 * Erzeugt ein zufälliges Token und dessen SHA-256-Hash.
 * Aufruf (lokal, nicht auf dem Server nötig):  php bin/make-token.php
 * Das Token nur im Testclient hinterlegen, den Hash in wp-config.php.
 */
if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}
$token = bin2hex( random_bytes( 32 ) );
fwrite( STDOUT, "TOKEN (geheim, für den Client / Header X-FC-Token):\n$token\n\n" );
fwrite( STDOUT, "HASH (für wp-config.php):\n" . hash( 'sha256', $token ) . "\n" );
