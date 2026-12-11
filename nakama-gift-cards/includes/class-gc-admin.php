<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * WooCommerce → Tarjetas de regalo.
 * Todas las acciones exigen manage_woocommerce y un nonce propio.
 */
class Nakama_GC_Admin {
	const SLUG       = 'nakama-gift-cards';
	const CAP        = 'manage_woocommerce';
	const MAX_BATCH  = 1000;
	const MAX_IMPORT = 2000;

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		foreach ( array( 'disable', 'adjust', 'resend', 'register', 'batch', 'activate', 'repair' ) as $action ) {
			add_action( 'admin_post_nakama_gc_' . $action, array( __CLASS__, 'handle_' . $action ) );
		}
	}

	public static function menu() {
		add_submenu_page( 'woocommerce', 'Tarjetas de regalo', 'Tarjetas de regalo', self::CAP, self::SLUG, array( __CLASS__, 'render_page' ) );
	}

	public static function assets( $hook ) {
		if ( false === strpos( (string) $hook, self::SLUG ) ) {
			return;
		}
		wp_enqueue_style( 'nakama-gift-cards-admin', NAKAMA_GC_URL . 'assets/css/admin.css', array(), NAKAMA_GC_VERSION );
	}

	/* ---------------------------------------------------------------------
	 * Etiquetas y URLs
	 * ------------------------------------------------------------------- */

	public static function page_url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	public static function card_url( $card_id ) {
		return self::page_url( array( 'card' => (int) $card_id ) );
	}

	public static function status_label( $status ) {
		$labels = array(
			'inactive' => 'Inactiva',
			'active'   => 'Activa',
			'disabled' => 'Deshabilitada',
			'depleted' => 'Sin saldo',
		);
		return isset( $labels[ $status ] ) ? $labels[ $status ] : $status;
	}

	public static function type_label( $type ) {
		return 'physical' === $type ? 'Física' : 'Digital';
	}

	public static function tx_label( $type ) {
		$labels = array(
			'issue'    => 'Emisión',
			'activate' => 'Activación',
			'redeem'   => 'Canje',
			'release'  => 'Devolución',
			'adjust'   => 'Ajuste',
			'disable'  => 'Deshabilitada',
		);
		return isset( $labels[ $type ] ) ? $labels[ $type ] : $type;
	}

	private static function money( $amount ) {
		return '$' . number_format( (float) $amount, 2, '.', ',' );
	}

	/* ---------------------------------------------------------------------
	 * Lógica de tarjetas físicas (sin interfaz: probada aparte)
	 * ------------------------------------------------------------------- */

	/**
	 * Extrae códigos de texto pegado o de un CSV.
	 * Texto: un código por línea (también acepta comas, punto y coma o tabs).
	 * CSV: solo la primera columna de cada fila.
	 */
	public static function parse_codes( $text, $first_column_only = false ) {
		$codes = array();
		$lines = preg_split( '/\r\n|\r|\n/', (string) $text );
		foreach ( $lines as $line ) {
			$cells = preg_split( '/[,;\t]/', $line );
			if ( $first_column_only ) {
				$cells = array( isset( $cells[0] ) ? $cells[0] : '' );
			}
			foreach ( $cells as $cell ) {
				$cell = trim( $cell, " \t\"'" );
				if ( '' !== $cell ) {
					$codes[] = $cell;
				}
			}
		}
		return $codes;
	}

	public static function new_batch_id( $prefix ) {
		$suffix = strtoupper( substr( bin2hex( random_bytes( 3 ) ), 0, 4 ) );
		return $prefix . '-' . gmdate( 'Ymd' ) . '-' . $suffix;
	}

	/** Registra códigos físicos como lote inactivo. */
	public static function register_physical( array $raw_codes, $batch_id ) {
		$result = array( 'created' => 0, 'duplicates' => 0, 'invalid' => 0, 'batch' => $batch_id );
		$seen   = array();
		foreach ( array_slice( $raw_codes, 0, self::MAX_IMPORT ) as $raw ) {
			$canonical = Nakama_GC_Codes::normalize( $raw );
			if ( '' === $canonical ) {
				$result['invalid']++;
				continue;
			}
			if ( isset( $seen[ $canonical ] ) || Nakama_GC_Repository::find_by_code( $canonical ) ) {
				$result['duplicates']++;
				continue;
			}
			$seen[ $canonical ] = true;
			$id = Nakama_GC_Repository::create( $canonical, array(
				'type'     => 'physical',
				'status'   => 'inactive',
				'amount'   => 0,
				'batch_id' => $batch_id,
			) );
			if ( $id ) {
				Nakama_GC_Repository::log( $id, 'issue', 0, 0, 0, sprintf( 'Registrada como física inactiva (lote %s)', $batch_id ) );
				$result['created']++;
			} else {
				$result['duplicates']++;
			}
		}
		return $result;
	}

	/** Genera N códigos inactivos para imprenta. Devuelve los códigos visibles. */
	public static function generate_batch( $count, $batch_id ) {
		$count = max( 1, min( self::MAX_BATCH, (int) $count ) );
		$codes = array();
		$tries = 0;
		while ( count( $codes ) < $count && $tries < $count * 3 ) {
			$tries++;
			$code = Nakama_GC_Codes::generate();
			$id   = Nakama_GC_Repository::create( $code, array(
				'type'     => 'physical',
				'status'   => 'inactive',
				'amount'   => 0,
				'batch_id' => $batch_id,
			) );
			if ( $id ) {
				Nakama_GC_Repository::log( $id, 'issue', 0, 0, 0, sprintf( 'Generada para imprenta (lote %s)', $batch_id ) );
				$codes[] = $code;
			}
		}
		return $codes;
	}

	/** Activa una tarjeta física vendida con su monto. */
	public static function activate_physical( $raw_code, $amount, $note = '' ) {
		$amount = Nakama_GC_Repository::money( $amount );
		if ( ! in_array( (int) $amount, Nakama_GC_Product::AMOUNTS, true ) || (float) (int) $amount !== $amount ) {
			return array( 'success' => false, 'message' => 'Elige uno de los montos permitidos: $300, $500, $1,000 o $2,000.' );
		}
		$card = Nakama_GC_Repository::find_by_code( $raw_code );
		if ( ! $card ) {
			return array( 'success' => false, 'message' => 'No existe una tarjeta registrada con ese código.' );
		}
		if ( 'inactive' !== $card['status'] ) {
			return array( 'success' => false, 'message' => sprintf( 'La tarjeta %s ya está en estado «%s»; no se puede activar otra vez.', Nakama_GC_Codes::mask( $card['last4'] ), self::status_label( $card['status'] ) ) );
		}
		if ( ! Nakama_GC_Repository::activate( $card['id'], $amount ) ) {
			return array( 'success' => false, 'message' => 'Otra persona activó esta tarjeta hace un momento. Revisa su detalle.' );
		}
		Nakama_GC_Repository::log( $card['id'], 'activate', $amount, $amount, 0, '' !== $note ? $note : 'Activada al venderse' );
		return array(
			'success' => true,
			'card_id' => (int) $card['id'],
			'message' => sprintf( 'Tarjeta %s activada con %s.', Nakama_GC_Codes::mask( $card['last4'] ), self::money( $amount ) ),
		);
	}

	/* ---------------------------------------------------------------------
	 * Acciones (admin-post)
	 * ------------------------------------------------------------------- */

	private static function guard( $action ) {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'No tienes permiso para administrar tarjetas de regalo.', 403 );
		}
		check_admin_referer( 'nakama_gc_' . $action );
	}

	private static function flash( $type, $text ) {
		set_transient( 'nakama_gc_flash_' . get_current_user_id(), array( 'type' => $type, 'text' => $text ), 120 );
	}

	private static function back( array $args = array() ) {
		wp_safe_redirect( self::page_url( $args ) );
		exit;
	}

	private static function posted_card_id() {
		return isset( $_POST['card_id'] ) ? absint( $_POST['card_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
	}

	public static function handle_disable() {
		self::guard( 'disable' );
		$id   = self::posted_card_id();
		$card = Nakama_GC_Repository::find( $id );
		if ( $card && Nakama_GC_Repository::disable( $id ) ) {
			$note = isset( $_POST['note'] ) ? sanitize_text_field( wp_unslash( $_POST['note'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			Nakama_GC_Repository::log( $id, 'disable', 0, $card['balance'], 0, '' !== $note ? $note : 'Deshabilitada desde el admin' );
			self::flash( 'success', 'Tarjeta deshabilitada. Ya no se puede canjear.' );
		} else {
			self::flash( 'error', 'La tarjeta no existe o ya estaba deshabilitada.' );
		}
		self::back( array( 'card' => $id ) );
	}

	public static function handle_adjust() {
		self::guard( 'adjust' );
		$id    = self::posted_card_id();
		$delta = isset( $_POST['delta'] ) ? (float) str_replace( ',', '', wp_unslash( $_POST['delta'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$note  = isset( $_POST['note'] ) ? sanitize_text_field( wp_unslash( $_POST['note'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( '' === trim( $note ) ) {
			self::flash( 'error', 'Escribe una nota que explique el ajuste.' );
			self::back( array( 'card' => $id ) );
		}
		$after = Nakama_GC_Repository::adjust( $id, $delta );
		if ( false === $after ) {
			self::flash( 'error', 'No se aplicó el ajuste: el monto es 0, dejaría el saldo negativo o la tarjeta no está activa.' );
		} else {
			Nakama_GC_Repository::log( $id, 'adjust', $delta, $after, 0, $note );
			self::flash( 'success', sprintf( 'Saldo ajustado. Nuevo saldo: %s.', self::money( $after ) ) );
		}
		self::back( array( 'card' => $id ) );
	}

	public static function handle_resend() {
		self::guard( 'resend' );
		$id = self::posted_card_id();
		if ( Nakama_GC_Emails::resend( $id ) ) {
			self::flash( 'success', 'Correo reenviado a quien recibe la tarjeta.' );
		} else {
			self::flash( 'error', 'No se pudo reenviar: la tarjeta no tiene correo de destino, pedido asociado o código guardado.' );
		}
		self::back( array( 'card' => $id ) );
	}

	public static function handle_register() {
		self::guard( 'register' );
		$text = isset( $_POST['codes'] ) ? sanitize_textarea_field( wp_unslash( $_POST['codes'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$codes = self::parse_codes( $text );
		if ( ! empty( $_FILES['csv']['tmp_name'] ) && is_uploaded_file( $_FILES['csv']['tmp_name'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			$csv   = (string) file_get_contents( $_FILES['csv']['tmp_name'], false, null, 0, 1024 * 1024 ); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.Security.ValidatedSanitizedInput
			$codes = array_merge( $codes, self::parse_codes( $csv, true ) );
		}
		if ( ! $codes ) {
			self::flash( 'error', 'Pega al menos un código o sube un CSV.' );
			self::back( array( 'tab' => 'register' ) );
		}
		$label = isset( $_POST['batch'] ) ? sanitize_key( wp_unslash( $_POST['batch'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$batch = '' !== $label ? strtoupper( substr( $label, 0, 40 ) ) : self::new_batch_id( 'FIS' );
		$r = self::register_physical( $codes, $batch );
		self::flash( $r['created'] ? 'success' : 'error', sprintf(
			'Lote %s: %d registradas como inactivas, %d repetidas y %d con formato inválido.',
			$r['batch'], $r['created'], $r['duplicates'], $r['invalid']
		) );
		self::back( array( 'tab' => 'list', 'batch' => $r['batch'] ) );
	}

	public static function handle_batch() {
		self::guard( 'batch' );
		$count = isset( $_POST['count'] ) ? absint( $_POST['count'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( $count < 1 || $count > self::MAX_BATCH ) {
			self::flash( 'error', 'Indica una cantidad entre 1 y 1,000.' );
			self::back( array( 'tab' => 'batch' ) );
		}
		$batch = self::new_batch_id( 'IMP' );
		$codes = self::generate_batch( $count, $batch );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="tarjetas-nakama-' . strtolower( $batch ) . '.csv"' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- BOM para Excel
		fputcsv( $out, array( 'codigo', 'ultimos4', 'lote' ) );
		foreach ( $codes as $code ) {
			fputcsv( $out, array( $code, Nakama_GC_Codes::last4( $code ), $batch ) );
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}

	public static function handle_activate() {
		self::guard( 'activate' );
		$code   = isset( $_POST['code'] ) ? sanitize_text_field( wp_unslash( $_POST['code'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$amount = isset( $_POST['amount'] ) ? absint( $_POST['amount'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$note   = isset( $_POST['note'] ) ? sanitize_text_field( wp_unslash( $_POST['note'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$r = self::activate_physical( $code, $amount, $note );
		self::flash( $r['success'] ? 'success' : 'error', $r['message'] );
		self::back( $r['success'] ? array( 'card' => $r['card_id'] ) : array( 'tab' => 'activate' ) );
	}

	public static function handle_repair() {
		self::guard( 'repair' );
		try {
			$id = Nakama_GC_Product::ensure_product();
			delete_option( Nakama_GC_Installer::SETUP_OPTION );
			self::flash( 'success', sprintf( 'Producto listo (ID %d) con sus cuatro montos, imágenes y categoría.', $id ) );
		} catch ( Throwable $error ) {
			self::flash( 'error', 'No se pudo crear el producto: ' . $error->getMessage() );
		}
		self::back( array( 'tab' => 'product' ) );
	}

	/* ---------------------------------------------------------------------
	 * Pantallas
	 * ------------------------------------------------------------------- */

	private static function render_flash() {
		$key   = 'nakama_gc_flash_' . get_current_user_id();
		$flash = get_transient( $key );
		if ( ! is_array( $flash ) ) {
			return;
		}
		delete_transient( $key );
		printf(
			'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
			'success' === $flash['type'] ? 'success' : 'error',
			esc_html( $flash['text'] )
		);
	}

	public static function render_page() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'No tienes permiso para ver esta página.' );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$card_id = isset( $_GET['card'] ) ? absint( $_GET['card'] ) : 0;
		$tab     = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'list';
		// phpcs:enable
		$tabs = array(
			'list'     => 'Listado',
			'activate' => 'Activar tarjeta vendida',
			'register' => 'Registrar físicas',
			'batch'    => 'Generar lote para imprenta',
			'product'  => 'Producto',
		);
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'list';
		}

		echo '<div class="wrap nk-gc-admin"><h1>Tarjetas de regalo</h1>';
		self::render_flash();
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $key => $label ) {
			printf(
				'<a href="%s" class="nav-tab%s">%s</a>',
				esc_url( self::page_url( array( 'tab' => $key ) ) ),
				( ! $card_id && $key === $tab ) ? ' nav-tab-active' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';

		if ( $card_id ) {
			self::render_detail( $card_id );
		} else {
			call_user_func( array( __CLASS__, 'render_' . $tab ) );
		}
		echo '</div>';
	}

	private static function render_list() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$args = array(
			'search'   => isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '',
			'status'   => isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '',
			'type'     => isset( $_GET['type'] ) ? sanitize_key( wp_unslash( $_GET['type'] ) ) : '',
			'batch_id' => isset( $_GET['batch'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_GET['batch'] ) ) ) : '',
			'page'     => isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1,
			'per_page' => 25,
		);
		// phpcs:enable
		list( $rows, $total ) = Nakama_GC_Repository::search( $args );
		?>
		<form method="get" class="nk-gc-filters">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>">
			<label class="screen-reader-text" for="nk-gc-s">Buscar</label>
			<input type="search" id="nk-gc-s" name="s" value="<?php echo esc_attr( $args['search'] ); ?>" placeholder="Últimos 4 dígitos o correo">
			<select name="status" aria-label="Estado">
				<option value="">Todos los estados</option>
				<?php foreach ( Nakama_GC_Repository::STATUSES as $status ) : ?>
					<option value="<?php echo esc_attr( $status ); ?>"<?php selected( $args['status'], $status ); ?>><?php echo esc_html( self::status_label( $status ) ); ?></option>
				<?php endforeach; ?>
			</select>
			<select name="type" aria-label="Tipo">
				<option value="">Digitales y físicas</option>
				<?php foreach ( Nakama_GC_Repository::TYPES as $type ) : ?>
					<option value="<?php echo esc_attr( $type ); ?>"<?php selected( $args['type'], $type ); ?>><?php echo esc_html( self::type_label( $type ) ); ?></option>
				<?php endforeach; ?>
			</select>
			<?php if ( '' !== $args['batch_id'] ) : ?>
				<input type="hidden" name="batch" value="<?php echo esc_attr( $args['batch_id'] ); ?>">
				<span class="nk-gc-chip">Lote <?php echo esc_html( $args['batch_id'] ); ?> <a href="<?php echo esc_url( self::page_url() ); ?>" aria-label="Quitar filtro de lote">×</a></span>
			<?php endif; ?>
			<button class="button">Filtrar</button>
		</form>
		<p class="nk-gc-total"><?php echo esc_html( sprintf( '%d tarjeta(s)', $total ) ); ?></p>
		<table class="widefat striped nk-gc-table">
			<thead><tr>
				<th>Tarjeta</th><th>Tipo</th><th>Estado</th><th>Monto</th><th>Saldo</th><th>Recibe</th><th>Pedido</th><th>Lote</th><th>Creada</th>
			</tr></thead>
			<tbody>
			<?php if ( ! $rows ) : ?>
				<tr><td colspan="9">No hay tarjetas con esos filtros.</td></tr>
			<?php endif; ?>
			<?php foreach ( $rows as $row ) : ?>
				<tr>
					<td><a href="<?php echo esc_url( self::card_url( $row['id'] ) ); ?>"><strong><?php echo esc_html( Nakama_GC_Codes::mask( $row['last4'] ) ); ?></strong></a></td>
					<td><?php echo esc_html( self::type_label( $row['type'] ) ); ?></td>
					<td><span class="nk-gc-status nk-gc-status--<?php echo esc_attr( $row['status'] ); ?>"><?php echo esc_html( self::status_label( $row['status'] ) ); ?></span></td>
					<td><?php echo esc_html( self::money( $row['initial_amount'] ) ); ?></td>
					<td><?php echo esc_html( self::money( $row['balance'] ) ); ?></td>
					<td><?php echo esc_html( $row['recipient_email'] ); ?></td>
					<td><?php self::order_link( $row['order_id'] ); ?></td>
					<td><?php echo esc_html( $row['batch_id'] ); ?></td>
					<td><?php echo esc_html( self::date( $row['created_at'] ) ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
		$pages = (int) ceil( $total / 25 );
		if ( $pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">';
			echo wp_kses_post( paginate_links( array(
				'base'    => add_query_arg( 'paged', '%#%' ),
				'format'  => '',
				'current' => max( 1, $args['page'] ),
				'total'   => $pages,
			) ) );
			echo '</div></div>';
		}
	}

	private static function order_link( $order_id ) {
		$order_id = (int) $order_id;
		if ( ! $order_id ) {
			echo '—';
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			echo esc_html( '#' . $order_id );
			return;
		}
		printf( '<a href="%s">#%s</a>', esc_url( $order->get_edit_order_url() ), esc_html( $order->get_order_number() ) );
	}

	private static function date( $mysql_gmt ) {
		if ( empty( $mysql_gmt ) ) {
			return '—';
		}
		$time = strtotime( $mysql_gmt . ' UTC' );
		return $time ? wp_date( 'd/m/Y H:i', $time ) : '—';
	}

	private static function nonce_form_open( $action ) {
		printf( '<form method="post" action="%s" class="nk-gc-form">', esc_url( admin_url( 'admin-post.php' ) ) );
		printf( '<input type="hidden" name="action" value="%s">', esc_attr( 'nakama_gc_' . $action ) );
		wp_nonce_field( 'nakama_gc_' . $action );
	}

	private static function render_detail( $card_id ) {
		$card = Nakama_GC_Repository::find( $card_id );
		if ( ! $card ) {
			echo '<p>No existe esa tarjeta.</p>';
			return;
		}
		$tx = Nakama_GC_Repository::transactions( $card_id );
		?>
		<p><a href="<?php echo esc_url( self::page_url() ); ?>">← Volver al listado</a></p>
		<div class="nk-gc-detail">
			<div class="nk-gc-card-summary">
				<h2>Tarjeta <?php echo esc_html( Nakama_GC_Codes::mask( $card['last4'] ) ); ?></h2>
				<table class="form-table" role="presentation"><tbody>
					<tr><th>Estado</th><td><span class="nk-gc-status nk-gc-status--<?php echo esc_attr( $card['status'] ); ?>"><?php echo esc_html( self::status_label( $card['status'] ) ); ?></span></td></tr>
					<tr><th>Tipo</th><td><?php echo esc_html( self::type_label( $card['type'] ) ); ?></td></tr>
					<tr><th>Monto inicial</th><td><?php echo esc_html( self::money( $card['initial_amount'] ) ); ?></td></tr>
					<tr><th>Saldo</th><td><strong><?php echo esc_html( self::money( $card['balance'] ) ); ?></strong> · Sin vencimiento</td></tr>
					<tr><th>Pedido</th><td><?php self::order_link( $card['order_id'] ); ?></td></tr>
					<tr><th>Comprador</th><td><?php echo esc_html( $card['purchaser_email'] ? $card['purchaser_email'] : '—' ); ?></td></tr>
					<tr><th>Recibe</th><td><?php echo esc_html( trim( $card['recipient_name'] . ' ' . ( $card['recipient_email'] ? '<' . $card['recipient_email'] . '>' : '' ) ) ?: '—' ); ?></td></tr>
					<?php if ( '' !== (string) $card['message'] ) : ?>
						<tr><th>Mensaje</th><td><?php echo esc_html( $card['message'] ); ?></td></tr>
					<?php endif; ?>
					<tr><th>Lote</th><td><?php echo esc_html( $card['batch_id'] ? $card['batch_id'] : '—' ); ?></td></tr>
					<tr><th>Activada</th><td><?php echo esc_html( self::date( $card['activated_at'] ) ); ?></td></tr>
					<tr><th>Creada</th><td><?php echo esc_html( self::date( $card['created_at'] ) ); ?></td></tr>
				</tbody></table>
			</div>

			<div class="nk-gc-actions">
				<?php if ( in_array( $card['status'], array( 'active', 'depleted' ), true ) ) : ?>
					<h3>Ajustar saldo</h3>
					<?php self::nonce_form_open( 'adjust' ); ?>
						<input type="hidden" name="card_id" value="<?php echo (int) $card['id']; ?>">
						<p><label>Monto a sumar o restar (usa signo menos para restar)<br><input type="number" name="delta" step="0.01" required></label></p>
						<p><label>Nota (obligatoria)<br><input type="text" name="note" class="regular-text" maxlength="200" required></label></p>
						<p><button class="button button-primary">Ajustar saldo</button></p>
					</form>
				<?php endif; ?>

				<?php if ( 'digital' === $card['type'] && '' !== $card['recipient_email'] && 'disabled' !== $card['status'] ) : ?>
					<h3>Reenviar correo</h3>
					<?php self::nonce_form_open( 'resend' ); ?>
						<input type="hidden" name="card_id" value="<?php echo (int) $card['id']; ?>">
						<p>Se enviará de nuevo a <?php echo esc_html( $card['recipient_email'] ); ?> con el código completo.</p>
						<p><button class="button">Reenviar correo</button></p>
					</form>
				<?php endif; ?>

				<?php if ( 'disabled' !== $card['status'] ) : ?>
					<h3>Deshabilitar</h3>
					<?php self::nonce_form_open( 'disable' ); ?>
						<input type="hidden" name="card_id" value="<?php echo (int) $card['id']; ?>">
						<p><label>Motivo (opcional)<br><input type="text" name="note" class="regular-text" maxlength="200"></label></p>
						<p><button class="button button-link-delete" onclick="return confirm('¿Deshabilitar esta tarjeta? Ya no se podrá canjear.');">Deshabilitar tarjeta</button></p>
					</form>
				<?php endif; ?>
			</div>
		</div>

		<h2>Bitácora</h2>
		<table class="widefat striped nk-gc-table">
			<thead><tr><th>Fecha</th><th>Movimiento</th><th>Monto</th><th>Saldo después</th><th>Pedido</th><th>Usuario</th><th>Nota</th></tr></thead>
			<tbody>
			<?php if ( ! $tx ) : ?>
				<tr><td colspan="7">Sin movimientos.</td></tr>
			<?php endif; ?>
			<?php foreach ( $tx as $row ) : ?>
				<?php $user = $row['user_id'] ? get_userdata( (int) $row['user_id'] ) : null; ?>
				<tr>
					<td><?php echo esc_html( self::date( $row['created_at'] ) ); ?></td>
					<td><?php echo esc_html( self::tx_label( $row['type'] ) ); ?></td>
					<td><?php echo esc_html( self::money( $row['amount'] ) ); ?></td>
					<td><?php echo esc_html( self::money( $row['balance_after'] ) ); ?></td>
					<td><?php self::order_link( $row['order_id'] ); ?></td>
					<td><?php echo esc_html( $user ? $user->display_name : '—' ); ?></td>
					<td><?php echo esc_html( $row['note'] ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	private static function amount_select() {
		echo '<select name="amount" required>';
		foreach ( Nakama_GC_Product::AMOUNTS as $amount ) {
			printf( '<option value="%d"%s>%s MXN</option>', (int) $amount, selected( 500, $amount, false ), esc_html( Nakama_GC_Product::amount_label( $amount ) ) );
		}
		echo '</select>';
	}

	private static function render_activate() {
		echo '<h2>Activar tarjeta vendida</h2><p>Usa esta opción al vender una tarjeta física en tienda o evento. Solo se activan tarjetas registradas e inactivas, y cada una se activa una vez.</p>';
		self::nonce_form_open( 'activate' );
		echo '<p><label>Código impreso<br><input type="text" name="code" class="regular-text code" placeholder="NK-XXXX-XXXX-XXXX" autocomplete="off" required></label></p>';
		echo '<p><label>Monto<br>';
		self::amount_select();
		echo '</label></p>';
		echo '<p><label>Nota (opcional, por ejemplo dónde se vendió)<br><input type="text" name="note" class="regular-text" maxlength="200"></label></p>';
		echo '<p><button class="button button-primary">Activar tarjeta</button></p></form>';
	}

	private static function render_register() {
		echo '<h2>Registrar tarjetas físicas</h2><p>Pega los códigos impresos (uno por línea) o sube un CSV con los códigos en la primera columna. Se guardan como un lote <strong>inactivo</strong>: nadie puede canjearlos hasta que los actives al venderlos.</p>';
		printf( '<form method="post" action="%s" enctype="multipart/form-data" class="nk-gc-form">', esc_url( admin_url( 'admin-post.php' ) ) );
		echo '<input type="hidden" name="action" value="nakama_gc_register">';
		wp_nonce_field( 'nakama_gc_register' );
		echo '<p><label>Códigos<br><textarea name="codes" rows="10" class="large-text code" placeholder="NK-ABCD-EFGH-JKLM"></textarea></label></p>';
		echo '<p><label>o archivo CSV<br><input type="file" name="csv" accept=".csv,text/csv"></label></p>';
		echo '<p><label>Nombre del lote (opcional)<br><input type="text" name="batch" class="regular-text" maxlength="40" placeholder="Se genera uno automáticamente"></label></p>';
		echo '<p><button class="button button-primary">Registrar lote inactivo</button></p></form>';
	}

	private static function render_batch() {
		echo '<h2>Generar lote para imprenta</h2><p>Crea códigos nuevos como tarjetas físicas inactivas y descarga un CSV para la imprenta. Guarda el archivo en un lugar seguro: es la única vez que verás los códigos completos en una lista.</p>';
		self::nonce_form_open( 'batch' );
		printf( '<p><label>Cantidad de tarjetas (máximo %s)<br><input type="number" name="count" min="1" max="%d" value="50" required></label></p>', esc_html( number_format( self::MAX_BATCH ) ), (int) self::MAX_BATCH );
		echo '<p><button class="button button-primary">Generar y descargar CSV</button></p></form>';

		echo '<h3>Plantillas de impresión</h3><p>85.6 × 54 mm con 3 mm de sangrado por lado (91.6 × 60 mm) a 300 dpi. El reverso trae la zona blanca para imprimir el código.</p><ul class="nk-gc-print-list">';
		foreach ( Nakama_GC_Product::AMOUNTS as $amount ) {
			printf( '<li><a href="%s" download>Frente %s</a></li>', esc_url( NAKAMA_GC_URL . 'assets/print/print-front-' . $amount . '.png' ), esc_html( Nakama_GC_Product::amount_label( $amount ) ) );
		}
		printf( '<li><a href="%s" download>Reverso con zona para el código</a></li>', esc_url( NAKAMA_GC_URL . 'assets/print/print-back.png' ) );
		echo '</ul>';
	}

	private static function render_product() {
		$id = Nakama_GC_Product::product_id();
		echo '<h2>Producto de tarjeta de regalo</h2>';
		if ( $id ) {
			printf(
				'<p>Producto actual: <a href="%s">%s</a> (ID %d) · <a href="%s" target="_blank" rel="noopener">Ver en la tienda</a></p>',
				esc_url( get_edit_post_link( $id ) ),
				esc_html( get_the_title( $id ) ),
				(int) $id,
				esc_url( get_permalink( $id ) )
			);
		} else {
			echo '<p>Todavía no existe el producto.</p>';
		}
		echo '<p>El botón crea el producto si falta o lo repara: montos de $300, $500, $1,000 y $2,000, variaciones virtuales, imágenes, categoría «Tarjetas de regalo» y textos. No duplica nada si ya existe.</p>';
		self::nonce_form_open( 'repair' );
		echo '<p><button class="button button-primary">Crear/reparar producto</button></p></form>';
	}
}
