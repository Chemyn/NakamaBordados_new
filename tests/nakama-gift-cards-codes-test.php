<?php
declare(strict_types=1);

require __DIR__ . '/nakama-gift-cards-test-stubs.php';
gc_load_plugin();

// Generación: formato, alfabeto sin ambiguos y unicidad.
$seen = array();
for ( $i = 0; $i < 500; $i++ ) {
	$code = Nakama_GC_Codes::generate();
	gc_assert_true( 1 === preg_match( '/^NK-[ABCDEFGHJKLMNPQRSTUVWXYZ2-9]{4}-[ABCDEFGHJKLMNPQRSTUVWXYZ2-9]{4}-[ABCDEFGHJKLMNPQRSTUVWXYZ2-9]{4}$/', $code ), 'Generated codes use NK-XXXX-XXXX-XXXX with the unambiguous base32 alphabet: ' . $code );
	gc_assert_same( 0, preg_match( '/[01OI]/', substr( $code, 3 ) ), 'Generated codes never contain 0, 1, O or I.' );
	$seen[ $code ] = true;
}
gc_assert_same( 500, count( $seen ), 'random_bytes produces distinct codes.' );
gc_assert_same( 32, strlen( Nakama_GC_Codes::ALPHABET ), 'The alphabet is a true base32 (5 bits per character).' );

// Normalización de lo que escribe el cliente.
gc_assert_same( 'NKABCDEFGHJKMN', Nakama_GC_Codes::normalize( 'nk-abcd-efgh-jkmn' ), 'Lowercase input with hyphens normalizes to the canonical form.' );
gc_assert_same( 'NKABCDEFGHJKMN', Nakama_GC_Codes::normalize( '  NK ABCD EFGH JKMN  ' ), 'Spaces are removed.' );
gc_assert_same( 'NKABCDEFGHJKMN', Nakama_GC_Codes::normalize( 'abcd-efgh-jkmn' ), 'The NK prefix is added when the customer types only the 12 characters.' );
gc_assert_same( 'NKABCDEFGHJKMN', Nakama_GC_Codes::normalize( "nk—abcd·efgh_jkmn\n" ), 'Any punctuation or line break is ignored.' );
gc_assert_same( '', Nakama_GC_Codes::normalize( '' ), 'Empty input is invalid.' );
gc_assert_same( '', Nakama_GC_Codes::normalize( 'abc' ), 'Too-short input is invalid.' );
gc_assert_same( '', Nakama_GC_Codes::normalize( str_repeat( 'A', 40 ) ), 'Too-long input is invalid.' );
gc_assert_same( 'PRINTER123', Nakama_GC_Codes::normalize( 'printer-123' ), 'Third-party physical codes keep their own shape (no NK prefix forced).' );

// Formato visible, últimos 4 y máscara.
gc_assert_same( 'NK-ABCD-EFGH-JKMN', Nakama_GC_Codes::format( 'nkabcdefghjkmn' ), 'Canonical codes are displayed in groups of four.' );
gc_assert_same( 'JKMN', Nakama_GC_Codes::last4( 'NK-ABCD-EFGH-JKMN' ), 'last4 uses the canonical code.' );
gc_assert_same( '••••JKMN', Nakama_GC_Codes::mask( 'JKMN' ), 'Masks show only the last four characters.' );

// Hash estable sin importar cómo se escriba.
gc_assert_same(
	Nakama_GC_Codes::hash( 'NK-ABCD-EFGH-JKMN' ),
	Nakama_GC_Codes::hash( 'nk abcd efgh jkmn' ),
	'The lookup hash is identical for every way of typing the same code.'
);
gc_assert_same( 64, strlen( Nakama_GC_Codes::hash( 'NK-ABCD-EFGH-JKMN' ) ), 'The hash is a sha256 hex digest.' );
gc_assert_true( Nakama_GC_Codes::hash( 'NK-ABCD-EFGH-JKMN' ) !== hash( 'sha256', 'NKABCDEFGHJKMN' ), 'The hash is salted with wp_salt (no rainbow-table lookups).' );

// Cifrado para reenviar.
if ( function_exists( 'openssl_encrypt' ) ) {
	$payload = Nakama_GC_Codes::encrypt( 'NK-ABCD-EFGH-JKMN' );
	gc_assert_true( 0 === strpos( $payload, 'v1:' ), 'Encrypted codes are versioned.' );
	gc_assert_true( false === strpos( $payload, 'ABCD' ), 'The stored payload does not reveal the code.' );
	gc_assert_same( 'NKABCDEFGHJKMN', Nakama_GC_Codes::decrypt( $payload ), 'The code can be decrypted with AUTH_KEY to resend the email.' );
	gc_assert_same( '', Nakama_GC_Codes::decrypt( 'v1:' . base64_encode( str_repeat( 'x', 40 ) ) ), 'Tampered payloads fail authentication.' );
} else {
	gc_assert_same( '', Nakama_GC_Codes::encrypt( 'NK-ABCD-EFGH-JKMN' ), 'Without OpenSSL nothing is stored in clear.' );
}

// Repositorio: búsqueda por cualquier forma del código.
list( $id, $code ) = gc_make_card( 500 );
$found = Nakama_GC_Repository::find_by_code( strtolower( str_replace( '-', ' ', $code ) ) );
gc_assert_same( (string) $id, $found['id'] ?? null, 'Cards are found by the normalized code.' );
gc_assert_same( false, strpos( json_encode( $wpdb->tables ), str_replace( '-', '', $code ) ), 'The plain code never reaches the database.' );
gc_assert_same( 0, Nakama_GC_Repository::create( $code, array( 'amount' => 300 ) ), 'A duplicate code is rejected by the unique hash.' );

echo "PHP Nakama Gift Cards code tests passed.\n";
