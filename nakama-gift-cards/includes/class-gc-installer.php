<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Esquema de datos. Las tarjetas no tienen columna de vencimiento: el saldo
 * no caduca. Montos en DECIMAL(12,2) para evitar errores de punto flotante.
 */
class Nakama_GC_Installer {
	const SCHEMA_VERSION = '1.0.0';
	const SCHEMA_OPTION  = 'nakama_gc_schema_version';
	const SETUP_OPTION   = 'nakama_gc_setup_pending';

	public static function cards_table() {
		global $wpdb;
		return $wpdb->prefix . 'nakama_gift_cards';
	}

	public static function tx_table() {
		global $wpdb;
		return $wpdb->prefix . 'nakama_gift_card_tx';
	}

	/** Activación: crea tablas y el producto (o lo deja pendiente si falta WooCommerce). */
	public static function activate() {
		self::install();
		update_option( self::SETUP_OPTION, 'yes', false );
		if ( class_exists( 'Nakama_GC_Product' ) && class_exists( 'WC_Product_Variable' ) ) {
			try {
				Nakama_GC_Product::ensure_product();
				delete_option( self::SETUP_OPTION );
			} catch ( Throwable $error ) {
				// Se reintenta en admin_init cuando WooCommerce esté listo.
			}
		}
	}

	public static function maybe_upgrade() {
		if ( self::SCHEMA_VERSION !== get_option( self::SCHEMA_OPTION ) ) {
			self::install();
		}
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$cards   = self::cards_table();
		$tx      = self::tx_table();

		// dbDelta exige dos espacios antes de la definición de PRIMARY KEY.
		dbDelta( "CREATE TABLE {$cards} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  code_hash char(64) NOT NULL,
  code_enc text NULL,
  last4 char(4) NOT NULL DEFAULT '',
  type varchar(10) NOT NULL DEFAULT 'digital',
  status varchar(10) NOT NULL DEFAULT 'inactive',
  initial_amount decimal(12,2) NOT NULL DEFAULT 0.00,
  balance decimal(12,2) NOT NULL DEFAULT 0.00,
  batch_id varchar(40) NOT NULL DEFAULT '',
  order_id bigint(20) unsigned NOT NULL DEFAULT 0,
  order_item_id bigint(20) unsigned NOT NULL DEFAULT 0,
  purchaser_email varchar(190) NOT NULL DEFAULT '',
  recipient_name varchar(120) NOT NULL DEFAULT '',
  recipient_email varchar(190) NOT NULL DEFAULT '',
  message text NULL,
  activated_at datetime NULL DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY code_hash (code_hash),
  KEY last4 (last4),
  KEY status (status),
  KEY batch_id (batch_id),
  KEY order_id (order_id),
  KEY purchaser_email (purchaser_email),
  KEY recipient_email (recipient_email)
) {$charset};" );

		dbDelta( "CREATE TABLE {$tx} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  card_id bigint(20) unsigned NOT NULL,
  type varchar(10) NOT NULL,
  amount decimal(12,2) NOT NULL DEFAULT 0.00,
  balance_after decimal(12,2) NOT NULL DEFAULT 0.00,
  order_id bigint(20) unsigned NOT NULL DEFAULT 0,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  note text NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY card_id (card_id),
  KEY order_id (order_id),
  KEY type (type)
) {$charset};" );

		update_option( self::SCHEMA_OPTION, self::SCHEMA_VERSION, false );
	}
}
