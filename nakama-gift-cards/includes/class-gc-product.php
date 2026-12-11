<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Producto "Tarjeta de regalo Nakama": variable, virtual, montos fijos.
 * ensure_product() es idempotente: se puede ejecutar tantas veces como haga
 * falta (activación y botón "Crear/reparar producto").
 */
class Nakama_GC_Product {
	const META          = '_nakama_gift_card';
	const AMOUNT_META   = '_nakama_gc_amount';
	const PRODUCT_OPTION = 'nakama_gc_product_id';
	const MEDIA_OPTION  = 'nakama_gc_media_ids';
	const CATEGORY_SLUG = 'tarjetas-de-regalo';
	const CATEGORY_NAME = 'Tarjetas de regalo';
	const PRODUCT_SLUG  = 'tarjeta-de-regalo-nakama';
	const PRODUCT_NAME  = 'Tarjeta de regalo Nakama';
	const ATTRIBUTE     = 'Monto';
	const AMOUNTS       = array( 300, 500, 1000, 2000 );

	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'maybe_finish_setup' ) );
	}

	/** Si la activación no pudo crear el producto, se completa aquí. */
	public static function maybe_finish_setup() {
		if ( 'yes' !== get_option( Nakama_GC_Installer::SETUP_OPTION ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_woocommerce' ) || ! class_exists( 'WC_Product_Variable' ) ) {
			return;
		}
		try {
			self::ensure_product();
			delete_option( Nakama_GC_Installer::SETUP_OPTION );
		} catch ( Throwable $error ) {
			// Se intentará en la siguiente carga del admin.
		}
	}

	public static function amount_label( $amount ) {
		return '$' . number_format( (float) $amount, 0, '.', ',' );
	}

	/** Producto, variación o ID: ¿es una tarjeta de regalo? */
	public static function is_gift_card_product( $product ) {
		if ( is_numeric( $product ) ) {
			$id = (int) $product;
			if ( $id <= 0 ) {
				return false;
			}
			if ( 'yes' === get_post_meta( $id, self::META, true ) ) {
				return true;
			}
			$parent = function_exists( 'wp_get_post_parent_id' ) ? (int) wp_get_post_parent_id( $id ) : 0;
			return $parent > 0 && 'yes' === get_post_meta( $parent, self::META, true );
		}
		if ( ! is_object( $product ) || ! method_exists( $product, 'get_meta' ) ) {
			return false;
		}
		if ( 'yes' === $product->get_meta( self::META ) ) {
			return true;
		}
		$parent = method_exists( $product, 'get_parent_id' ) ? (int) $product->get_parent_id() : 0;
		return $parent > 0 && 'yes' === get_post_meta( $parent, self::META, true );
	}

	/** Monto nominal de una variación (o del precio si falta la meta). */
	public static function amount_for( $product ) {
		if ( ! is_object( $product ) ) {
			return 0.0;
		}
		$amount = method_exists( $product, 'get_meta' ) ? (float) $product->get_meta( self::AMOUNT_META ) : 0.0;
		if ( $amount <= 0 && method_exists( $product, 'get_regular_price' ) ) {
			$amount = (float) $product->get_regular_price();
		}
		return Nakama_GC_Repository::money( $amount );
	}

	/** ¿El carrito trae al menos una tarjeta de regalo? */
	public static function cart_has_gift_cards( $cart = null ) {
		if ( null === $cart ) {
			$cart = function_exists( 'WC' ) && WC() ? WC()->cart : null;
		}
		if ( ! $cart || ! method_exists( $cart, 'get_cart' ) ) {
			return false;
		}
		foreach ( (array) $cart->get_cart() as $item ) {
			$product = isset( $item['data'] ) ? $item['data'] : null;
			$id      = isset( $item['product_id'] ) ? (int) $item['product_id'] : 0;
			if ( ( $product && self::is_gift_card_product( $product ) ) || ( $id && self::is_gift_card_product( $id ) ) ) {
				return true;
			}
		}
		return false;
	}

	public static function product_id() {
		$id = (int) get_option( self::PRODUCT_OPTION, 0 );
		if ( $id && 'product' === get_post_type( $id ) && 'trash' !== get_post_status( $id ) ) {
			return $id;
		}
		$found = get_posts( array(
			'post_type'      => 'product',
			'post_status'    => array( 'publish', 'draft', 'private', 'pending' ),
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'meta_key'       => self::META, // phpcs:ignore WordPress.DB.SlowDBQuery
			'meta_value'     => 'yes',      // phpcs:ignore WordPress.DB.SlowDBQuery
		) );
		return $found ? (int) $found[0] : 0;
	}

	/**
	 * Crea o repara el producto. Devuelve el ID del producto.
	 * No borra variaciones extra: solo asegura las cuatro oficiales.
	 */
	public static function ensure_product() {
		if ( ! class_exists( 'WC_Product_Variable' ) ) {
			throw new RuntimeException( 'WooCommerce no está cargado.' );
		}

		$category_id = self::ensure_category();
		$media       = self::import_images();
		$product_id  = self::product_id();
		$product     = $product_id ? wc_get_product( $product_id ) : null;

		if ( ! $product || ! $product->is_type( 'variable' ) ) {
			$product = new WC_Product_Variable();
			$product->set_status( 'publish' );
			$product->set_slug( self::PRODUCT_SLUG );
		}

		$attribute = new WC_Product_Attribute();
		$attribute->set_id( 0 );
		$attribute->set_name( self::ATTRIBUTE );
		$attribute->set_options( array_map( array( __CLASS__, 'amount_label' ), self::AMOUNTS ) );
		$attribute->set_visible( true );
		$attribute->set_variation( true );

		$product->set_name( self::PRODUCT_NAME );
		$product->set_description( self::description() );
		$product->set_short_description( self::short_description() );
		$product->set_attributes( array( $attribute ) );
		$product->set_default_attributes( array( sanitize_title( self::ATTRIBUTE ) => self::amount_label( 500 ) ) );
		$product->set_tax_status( 'none' );
		$product->set_sold_individually( false );
		$product->set_reviews_allowed( false );
		$product->set_catalog_visibility( 'visible' );
		if ( $category_id ) {
			$product->set_category_ids( array( $category_id ) );
		}
		if ( ! empty( $media['product-500.png'] ) ) {
			$product->set_image_id( $media['product-500.png'] );
		}
		$gallery = array();
		foreach ( self::AMOUNTS as $amount ) {
			if ( ! empty( $media[ 'product-' . $amount . '.png' ] ) ) {
				$gallery[] = $media[ 'product-' . $amount . '.png' ];
			}
		}
		$product->set_gallery_image_ids( $gallery );
		$product->update_meta_data( self::META, 'yes' );
		$product_id = $product->save();

		self::ensure_variations( $product, $media );

		update_option( self::PRODUCT_OPTION, $product_id, false );
		if ( class_exists( 'WC_Product_Variable' ) && method_exists( 'WC_Product_Variable', 'sync' ) ) {
			WC_Product_Variable::sync( $product_id );
		}
		if ( function_exists( 'wc_delete_product_transients' ) ) {
			wc_delete_product_transients( $product_id );
		}
		return (int) $product_id;
	}

	private static function ensure_variations( $product, array $media ) {
		$key      = 'attribute_' . sanitize_title( self::ATTRIBUTE );
		$existing = array();
		foreach ( $product->get_children() as $child_id ) {
			$variation = wc_get_product( $child_id );
			if ( ! $variation ) {
				continue;
			}
			$amount = (int) $variation->get_meta( self::AMOUNT_META );
			if ( $amount ) {
				$existing[ $amount ] = $variation;
			}
		}

		foreach ( self::AMOUNTS as $amount ) {
			$variation = isset( $existing[ $amount ] ) ? $existing[ $amount ] : new WC_Product_Variation();
			$variation->set_parent_id( $product->get_id() );
			$variation->set_attributes( array( substr( $key, strlen( 'attribute_' ) ) => self::amount_label( $amount ) ) );
			$variation->set_regular_price( (string) $amount );
			$variation->set_sale_price( '' );
			$variation->set_virtual( true );
			$variation->set_downloadable( false );
			$variation->set_manage_stock( false );
			$variation->set_stock_status( 'instock' );
			$variation->set_tax_status( 'none' );
			$variation->set_status( 'publish' );
			if ( ! $variation->get_id() ) {
				// SKU solo al crear: si ya existe en otro producto, se omite.
				$sku = 'NK-GC-' . $amount;
				if ( ! function_exists( 'wc_get_product_id_by_sku' ) || ! wc_get_product_id_by_sku( $sku ) ) {
					$variation->set_sku( $sku );
				}
			}
			if ( ! empty( $media[ 'product-' . $amount . '.png' ] ) ) {
				$variation->set_image_id( $media[ 'product-' . $amount . '.png' ] );
			}
			$variation->update_meta_data( self::META, 'yes' );
			$variation->update_meta_data( self::AMOUNT_META, $amount );
			$variation->save();
		}
	}

	private static function ensure_category() {
		$term = get_term_by( 'slug', self::CATEGORY_SLUG, 'product_cat' );
		if ( $term && ! is_wp_error( $term ) ) {
			return (int) $term->term_id;
		}
		$created = wp_insert_term( self::CATEGORY_NAME, 'product_cat', array( 'slug' => self::CATEGORY_SLUG ) );
		return is_wp_error( $created ) ? 0 : (int) $created['term_id'];
	}

	/** Importa las imágenes de assets/images a la biblioteca (una sola vez por archivo). */
	public static function import_images() {
		$map   = (array) get_option( self::MEDIA_OPTION, array() );
		$files = array();
		foreach ( self::AMOUNTS as $amount ) {
			$files[] = 'product-' . $amount . '.png';
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		foreach ( $files as $file ) {
			if ( ! empty( $map[ $file ] ) && 'attachment' === get_post_type( (int) $map[ $file ] ) ) {
				continue;
			}
			$source = NAKAMA_GC_PATH . 'assets/images/' . $file;
			if ( ! is_readable( $source ) ) {
				continue;
			}
			$upload = wp_upload_bits( 'nakama-' . $file, null, file_get_contents( $source ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			if ( ! empty( $upload['error'] ) ) {
				continue;
			}
			$amount = (int) preg_replace( '/\D/', '', $file );
			$title  = sprintf( 'Tarjeta de regalo Nakama de %s MXN', self::amount_label( $amount ) );
			$attachment_id = wp_insert_attachment( array(
				'post_mime_type' => 'image/png',
				'post_title'     => $title,
				'post_content'   => '',
				'post_status'    => 'inherit',
			), $upload['file'] );
			if ( ! $attachment_id || is_wp_error( $attachment_id ) ) {
				continue;
			}
			wp_update_attachment_metadata( $attachment_id, wp_generate_attachment_metadata( $attachment_id, $upload['file'] ) );
			update_post_meta( $attachment_id, '_wp_attachment_image_alt', $title );
			$map[ $file ] = (int) $attachment_id;
		}

		update_option( self::MEDIA_OPTION, $map, false );
		return $map;
	}

	/** Descripción corta (copy: situación A, a partir de los hechos del producto). */
	public static function short_description() {
		return '<p>¿No sabes su talla ni cuál es su anime favorito? Regálale saldo para que elija su propio bordado en Nakama. Le llega un código por correo y el saldo no vence.</p>';
	}

	public static function description() {
		return implode( "\n", array(
			'<h3>Que elija su bordado</h3>',
			'<p>Tú eliges el monto y a quién se la mandamos. Quien la recibe usa el código en nakamabordados.com para pedir la playera, sudadera o gorra que quiera, en su talla y con su personaje.</p>',
			'<h3>Cómo funciona</h3>',
			'<ol>',
			'<li>Elige el monto: $300, $500, $1,000 o $2,000 MXN.</li>',
			'<li>Al pagar, decide si te la enviamos a ti o directo a la otra persona, con un mensaje de hasta 200 caracteres.</li>',
			'<li>En cuanto se confirma tu pago, enviamos el código por correo. Si pagas por transferencia, sale cuando recibimos el depósito.</li>',
			'<li>Para canjearla, escribe el código en «¿Tienes una tarjeta de regalo?» en la página de pago.</li>',
			'</ol>',
			'<h3>Lo que conviene saber</h3>',
			'<ul>',
			'<li>El saldo no vence. Si el pedido cuesta menos, lo que sobra queda para la próxima compra.</li>',
			'<li>Sirve para prendas y envío. Si el pedido cuesta más, la diferencia se paga con cualquier método de pago.</li>',
			'<li>Se pueden usar hasta 3 tarjetas en un mismo pedido.</li>',
			'<li>Es digital: no enviamos nada físico, así que no paga envío.</li>',
			'</ul>',
		) );
	}
}
