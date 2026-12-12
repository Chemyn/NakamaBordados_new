<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ );
define( 'MINUTE_IN_SECONDS', 60 );

$GLOBALS['test_upload_dir'] = sys_get_temp_dir() . '/nakama-snapshots-' . uniqid();
$GLOBALS['test_actions']    = array();
$GLOBALS['test_scheduled']  = array();
$GLOBALS['test_lists']      = array();
$GLOBALS['test_terms']      = array();

function add_action( $hook, $callback, $priority = 10 ) { $GLOBALS['test_actions'][ $hook ][] = $callback; }
function wp_upload_dir( $time = null, $create = true ) { return array( 'basedir' => $GLOBALS['test_upload_dir'], 'error' => false ); }
function wp_mkdir_p( $dir ) { return is_dir( $dir ) || mkdir( $dir, 0777, true ); }
function wp_json_encode( $data, $flags = 0 ) { return json_encode( $data, $flags ); }
function wp_next_scheduled( $hook ) {
    foreach ( $GLOBALS['test_scheduled'] as $event ) {
        if ( $event[1] === $hook ) {
            return $event[0];
        }
    }
    return false;
}
function wp_schedule_single_event( $timestamp, $hook ) { $GLOBALS['test_scheduled'][] = array( $timestamp, $hook ); return true; }
function wp_schedule_event( $timestamp, $recurrence, $hook ) { $GLOBALS['test_scheduled'][] = array( $timestamp, $hook, $recurrence ); return true; }
function get_transient( $key ) { return false; }
function set_transient( $key, $value, $ttl ) { return true; }
function get_terms( $args ) { return $GLOBALS['test_terms']; }
function update_option( $key, $value, $autoload = null ) { $GLOBALS['test_options'][ $key ] = $value; return true; }

final class WP_REST_Request {
    public $params = array();
    public function __construct( $method, $route ) {}
    public function set_param( $key, $value ) { $this->params[ $key ] = $value; }
}
final class WP_REST_Response {
    public function __construct( private $data ) {}
    public function get_data() { return $this->data; }
}

function nakama_products_list( $request ) {
    $key = ( $request->params['category'] ?? 'all' ) . ':' . $request->params['limit'];
    if ( ! array_key_exists( $key, $GLOBALS['test_lists'] ) ) {
        return new WP_REST_Response( null );
    }
    return new WP_REST_Response( $GLOBALS['test_lists'][ $key ] );
}
function nakama_get_maintenance_status() {
    return new WP_REST_Response( array( 'maintenanceMode' => true, 'message' => 'Volvemos pronto' ) );
}
function nakama_hero_rest_get() {
    return new WP_REST_Response( array( 'home' => array( 'mode' => 'video', 'webm' => 'https://x/hero.webm' ) ) );
}

require __DIR__ . '/../nakama-static-snapshots.php';

function assert_same( $expected, $actual, string $message ): void {
    if ( $expected !== $actual ) {
        fwrite( STDERR, "FAIL: {$message}\nExpected: " . var_export( $expected, true ) . "\nActual: " . var_export( $actual, true ) . "\n" );
        exit( 1 );
    }
}

function read_snapshot( string $name ) {
    $path = nakama_snapshot_path( $name );
    return file_exists( $path ) ? json_decode( (string) file_get_contents( $path ), true ) : null;
}

function product_page( array $names ): array {
    return array(
        'products' => array_map( fn( $name ) => array( 'id' => $name, 'name' => $name ), $names ),
        'pageInfo' => array( 'hasNextPage' => false, 'endCursor' => null ),
        'categories' => array(),
        'tags' => array(),
    );
}

// Los nombres de archivo no aceptan rutas.
assert_same( '', nakama_snapshot_path( '../wp-config' ), 'rejects path traversal names' );
assert_same( '', nakama_snapshot_path( 'Site_Config' ), 'rejects names outside [a-z0-9-]' );
assert_same( false, nakama_snapshot_write( '../escape', array( 'x' => 1 ) ), 'refuses to write invalid names' );
assert_same( '../escape', $GLOBALS['test_options']['nakama_snapshot_last_error']['snapshot'], 'records the failed snapshot for the admin diagnostic' );

// Los listados coinciden con los parámetros que usa el frontend.
$lists = nakama_snapshot_product_lists();
assert_same( array( 'limit' => 20, 'orderby' => 'sales' ), $lists['bestsellers'], 'bestsellers uses the home limit and order' );
assert_same( array( 'limit' => 12, 'category' => 'gorras' ), $lists['home-gorras'], 'home rows use 12 products' );
assert_same( array( 'limit' => 16, 'category' => 'lisas' ), $lists['store-lisas'], 'store pages use 16 products' );
assert_same( array( 'limit' => 16 ), $lists['store-all'], 'store first page has no category' );

// Primera generación: escribe los listados con productos.
$GLOBALS['test_lists'] = array(
    'all:20'      => product_page( array( 'luffy', 'zoro' ) ),
    'bordados:12' => product_page( array( 'ace' ) ),
    'gorras:12'   => product_page( array() ),
);
nakama_snapshots_regenerate_products();
$bestsellers = read_snapshot( 'products-bestsellers' );
assert_same( array( 'luffy', 'zoro' ), array_column( $bestsellers['products'], 'id' ), 'writes the bestsellers snapshot' );
assert_same( true, isset( $bestsellers['generatedAt'] ), 'stamps the generation time' );
assert_same( 'ace', read_snapshot( 'products-home-bordados' )['products'][0]['id'], 'writes a home category row' );
assert_same( null, read_snapshot( 'products-home-gorras' ), 'an empty category publishes no snapshot' );
assert_same( null, read_snapshot( 'products-store-all' ), 'a list that could not be built publishes no snapshot' );

// Un fallo al construir (null) conserva el snapshot anterior.
$GLOBALS['test_lists'] = array( 'bordados:12' => product_page( array( 'ace' ) ) );
nakama_snapshots_regenerate_products();
assert_same( array( 'luffy', 'zoro' ), array_column( read_snapshot( 'products-bestsellers' )['products'], 'id' ), 'a failed build keeps the previous snapshot' );

// Una categoría que quedó vacía borra su snapshot: el frontend vuelve al REST.
$GLOBALS['test_lists'] = array( 'bordados:12' => product_page( array() ) );
nakama_snapshots_regenerate_products();
assert_same( null, read_snapshot( 'products-home-bordados' ), 'an emptied category removes its snapshot' );

// No quedan archivos temporales.
$leftovers = glob( nakama_snapshot_dir() . '/*.tmp' );
assert_same( array(), $leftovers, 'atomic writes leave no temporary files' );

// site-config.json: mantenimiento, hero y categorías con el shape del menú.
$GLOBALS['test_terms'] = array(
    (object) array( 'term_id' => 10, 'name' => 'Bordados', 'slug' => 'bordados', 'parent' => 0 ),
    (object) array( 'term_id' => 11, 'name' => 'One Piece &amp; Co', 'slug' => 'one-piece', 'parent' => 10 ),
);
assert_same( true, nakama_snapshots_regenerate_site_config(), 'writes the site config' );
$config = read_snapshot( 'site-config' );
assert_same( true, $config['maintenance']['maintenanceMode'], 'includes the maintenance status' );
assert_same( 'video', $config['hero']['home']['mode'], 'includes the hero config' );
assert_same(
    array( 'id' => 11, 'name' => 'One Piece & Co', 'slug' => 'one-piece', 'parentSlug' => 'bordados' ),
    $config['categories'][1],
    'maps categories to the WPCategory shape with decoded names'
);
assert_same( null, $config['categories'][0]['parentSlug'], 'top-level categories have no parent' );

// Hooks: un cambio de versión de productos programa una sola regeneración.
$GLOBALS['test_scheduled'] = array();
nakama_snapshots_schedule_products();
nakama_snapshots_schedule_products();
assert_same( 1, count( $GLOBALS['test_scheduled'] ), 'debounces product snapshot regeneration' );
assert_same( true, in_array( 'nakama_snapshots_schedule_products', $GLOBALS['test_actions']['update_option_nakama_products_cache_ver'], true ), 'listens to product cache bumps' );
assert_same( true, in_array( 'nakama_snapshots_regenerate_site_config', $GLOBALS['test_actions']['update_option_nakama_maintenance_mode'], true ), 'regenerates site config when maintenance changes' );
assert_same( true, in_array( 'nakama_snapshots_regenerate_site_config', $GLOBALS['test_actions']['update_option_nakama_hero_config'], true ), 'regenerates site config when the hero changes' );

array_map( 'unlink', glob( nakama_snapshot_dir() . '/*' ) );
rmdir( nakama_snapshot_dir() );
rmdir( $GLOBALS['test_upload_dir'] );

echo "nakama-static-snapshots tests passed\n";
