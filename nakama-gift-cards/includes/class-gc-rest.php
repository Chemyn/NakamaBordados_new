<?php
/**
 * Consulta de saldo para el frontend: POST /wp-json/nakama/v1/gift-card-balance
 * con { "code": "NK-XXXX-XXXX-XXXX" }.
 *
 * Solo responde estado y saldo; nunca datos del comprador ni del destinatario.
 * Comparte el límite de intentos del canje (5 cada 10 minutos por IP) para que
 * no sirva para adivinar códigos.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Nakama_GC_Rest {

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes() {
		register_rest_route( 'nakama/v1', '/gift-card-balance', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'balance' ),
			'permission_callback' => '__return_true',
			'args'                => array(
				'code' => array( 'type' => 'string', 'required' => true ),
			),
		) );
	}

	/**
	 * Respuesta pública según el estado de la tarjeta (sin el código completo).
	 *
	 * @param array|null $card Fila de la tabla de tarjetas.
	 */
	public static function describe( $card ) {
		if ( ! $card ) {
			return array( 'status' => 'not_found', 'message' => 'No encontramos una tarjeta con ese código. Revisa que esté bien escrito.' );
		}
		$last4 = Nakama_GC_Codes::mask( $card['last4'] );
		switch ( $card['status'] ) {
			case 'active':
				$balance = (float) $card['balance'];
				return array(
					'status'  => 'active',
					'balance' => $balance,
					'last4'   => $last4,
					'message' => sprintf( 'La tarjeta %s tiene $%s MXN de saldo disponible. No vence.', $last4, number_format( $balance, 2, '.', ',' ) ),
				);
			case 'depleted':
				return array( 'status' => 'depleted', 'balance' => 0, 'last4' => $last4, 'message' => sprintf( 'La tarjeta %s ya no tiene saldo.', $last4 ) );
			case 'inactive':
				return array( 'status' => 'inactive', 'last4' => $last4, 'message' => sprintf( 'La tarjeta %s todavía no está activada. Si la compraste en tienda, escríbenos por WhatsApp.', $last4 ) );
			default:
				return array( 'status' => 'disabled', 'last4' => $last4, 'message' => sprintf( 'La tarjeta %s no se puede usar. Escríbenos por WhatsApp para revisarla.', $last4 ) );
		}
	}

	public static function balance( $request ) {
		if ( Nakama_GC_Checkout::rate_limited() ) {
			return new WP_REST_Response(
				array( 'status' => 'rate_limited', 'message' => 'Hiciste demasiados intentos. Espera 10 minutos y vuelve a intentarlo.' ),
				429
			);
		}
		Nakama_GC_Checkout::register_attempt();

		$code = (string) $request->get_param( 'code' );
		if ( '' === Nakama_GC_Codes::normalize( $code ) ) {
			return new WP_REST_Response( array( 'status' => 'invalid', 'message' => 'Escribe el código completo de tu tarjeta.' ), 400 );
		}

		$response = new WP_REST_Response( self::describe( Nakama_GC_Repository::find_by_code( $code ) ), 200 );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}
}
