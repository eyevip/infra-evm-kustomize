<?php
// Init container of phpfpm: writes include/credentials.json of PHP's system client
// (Executive\System) and registers that client in evip_oauth_clients.
// The secret is kept on the eyevip-data volume, so restarts and replicas reuse it.

$tenant = getenv( 'EVM_TENANT' );
if( !$tenant ) {
	echo "EVM_TENANT not set, no system client created\n";
	exit( 0 );
}

$env = static function( string $name ): string {
	$value = getenv( $name );
	if( $value === false || $value === '' ) {
		fwrite( STDERR, "{$name} not set\n" );
		exit( 1 );
	}
	return $value;
};

$store  = '/eyevip-data/data/credentials';
$file   = "{$store}/credentials.json";
$target = '/credentials/credentials.json';

umask( 0027 );
if( !is_dir( $store ) && !mkdir( $store, 0750, true ) && !is_dir( $store ) ) {
	fwrite( STDERR, "cannot create {$store}\n" );
	exit( 1 );
}

if( !is_file( $file ) ) {
	$grpc = json_decode( getenv( 'EVM_ADDRESS' ) ?: '{"address":"evm-graphql:3060"}', true, 8, JSON_THROW_ON_ERROR );
	$tmp  = tempnam( $store, 'tmp' );
	file_put_contents( $tmp, json_encode( [
		'tenant'   => $tenant,
		'evm_grpc' => $grpc,
		'client'   => [
			'type'          => 'client_credentials',
			'client_id'     => 'system-' . bin2hex( random_bytes( 8 ) ),
			'client_secret' => bin2hex( random_bytes( 32 ) ),
		],
	], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) );
	chmod( $tmp, 0640 );
	// link() fails if the file exists: of two starting replicas one wins.
	@link( $tmp, $file );
	unlink( $tmp );
}

$credentials = json_decode( file_get_contents( $file ), true, 8, JSON_THROW_ON_ERROR );
$client      = $credentials['client'];

$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
$db      = json_decode( getenv( 'DB_OPTIONS' ) ?: '{}', true ) ?: [];
if( !empty( $db['ssl'] ) ) {
	$options[PDO::MYSQL_ATTR_SSL_CA] = $db['ssl_certs']['ca_certificate'] ?? '/etc/ssl/certs/ca-certificates.crt';
	$options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = (bool) ( $db['ssl_verify'] ?? true );
}

// The tables are created by the database-setup job, which may still be running.
while( true ) {
	try {
		$pdo = new PDO(
			sprintf( 'mysql:host=%s;port=%s;dbname=%s', $env( 'DB_HOST' ), getenv( 'DB_PORT' ) ?: '3306', $env( 'DB_NAME' ) ),
			$env( 'DB_USER' ),
			$env( 'DB_PASSWORD' ),
			$options
		);
		// user_id stays NULL: a bot client, which is what `act-as` requires.
		$pdo->prepare(
			'INSERT INTO evip_oauth_clients (client_id, client_secret, grant_types, scope)
			 VALUES (?, ?, ?, ?)
			 ON DUPLICATE KEY UPDATE client_id = client_id'
		)->execute( [$client['client_id'], $client['client_secret'], 'client_credentials', 'instance-config act-as'] );
		break;
	} catch( PDOException $e ) {
		echo "waiting for the database: {$e->getMessage()}\n";
		sleep( 3 );
	}
}

if( !copy( $file, $target ) ) {
	exit( 1 );
}
chmod( $target, 0640 );
echo "system client {$client['client_id']} of tenant {$tenant} ready\n";
