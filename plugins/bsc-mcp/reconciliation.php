<?php
/** Aggregate checks only. Never call payment hooks or change a WooCommerce order. */

namespace BSC\MCP;

defined( 'ABSPATH' ) || exit;

final class Reconciliation {
	private const SIZE = 4;

	/** Read only IDs already attached to this order, including failed attempts. */
	private static function attempts( \WC_Order $order ): array {
		$ids = array(
			$order->get_transaction_id(),
			$order->get_meta( '_bsc_wompi_approved_id', true ),
			$order->get_meta( '_bsc_wompi_pending_id', true ),
		);
		// WooCommerce can append the new order status after the gateway's fixed message.
		$notes = wc_get_order_notes( array( 'order_id' => $order->get_id(), 'type' => 'internal', 'limit' => 51 ) );
		foreach ( $notes as $note ) {
			if ( preg_match( '/^(?:Intento Wompi no aprobado: |Wompi reportó otra transacción aprobada: )([a-zA-Z0-9_-]{1,200})(?=[.;\s]|$)/u', $note->content, $m ) ) {
				$ids[] = $m[1];
			}
		}
		$ids = array_values( array_unique( array_filter( $ids, static fn( $id ) => is_string( $id ) && preg_match( '/^[a-zA-Z0-9_-]{1,200}$/D', $id ) ) ) );
		return array( array_slice( $ids, 0, 3 ), count( $ids ) > 3 || count( $notes ) > 50 );
	}

	/** Never log or return the gateway response. No user-supplied host, credential or ID. */
	private static function lookup( string $id ): ?array {
		if ( ! class_exists( 'Wompi_Portal_Pagos_Main' ) || 'yes' === \Wompi_Portal_Pagos_Main::get_setting( 'testmode' ) ) {
			return null;
		}
		$key = \Wompi_Portal_Pagos_Main::get_setting( 'private_key' );
		if ( ! is_string( $key ) || ! str_starts_with( $key, 'prv_prod_' ) ) {
			return null;
		}
		$response = wp_safe_remote_get(
			'https://production.wompi.co/v1/transactions/' . rawurlencode( $id ),
			array(
				'headers'             => array( 'Authorization' => 'Bearer ' . $key ),
				'redirection'         => 0,
				'sslverify'           => true,
				'timeout'             => 3,
				'limit_response_size' => 131072,
			)
		);
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}
		$data = json_decode( wp_remote_retrieve_body( $response ), true, 32 )['data'] ?? null;
		return is_array( $data ) && ( $data['id'] ?? null ) === $id ? $data : null;
	}

	private static function decline_reason( $text ): string {
		$text = is_string( $text ) ? $text : '';
		return match ( true ) {
			(bool) preg_match( '/no pudo autenticar/iu', $text ) => 'authentication',
			(bool) preg_match( '/tarjeta restringida/iu', $text ) => 'restricted',
			(bool) preg_match( '/(?:opci[oó]n|medio) de pago no est[aá] disponible/iu', $text ) => 'unavailable',
			(bool) preg_match( '/rechazada por el usuario/iu', $text ) => 'user_rejected',
			default => 'unspecified',
		};
	}

	/** Counts for this page only. A missing or unreachable transaction is never a decline. */
	public static function page( iterable $rows, int $page, callable $eligible, callable $paid ): array {
		$totals = array_fill_keys( array( 'matched_paid', 'approved_not_recorded', 'multiple_approved', 'mismatch', 'declined', 'pending', 'voided', 'error', 'no_id', 'unknown' ), 0 );
		$attempts = array_fill_keys( array( 'APPROVED', 'DECLINED', 'PENDING', 'VOIDED', 'ERROR', 'unavailable', 'mismatch', 'payment_link' ), 0 );
		$reasons = array_fill_keys( array( 'authentication', 'user_rejected', 'restricted', 'unavailable', 'unspecified' ), 0 );
		$no_id_stages = array_fill_keys( array( 'checkout', 'prepared', 'unknown' ), 0 );
		$age_groups = array_fill_keys( array( 'h24', 'd7' ), array( 'eligible' => 0, 'no_id' => 0, 'matched_paid' => 0, 'pending' => 0, 'declined' => 0 ) );
		$now = time();
		$skip = ( $page - 1 ) * self::SIZE;
		$next_page = null;
		$orders = $retries = $incomplete = 0;
		$deadline = microtime( true ) + 15;
		foreach ( $rows as $order ) {
			if ( ! $eligible( $order ) || $skip-- > 0 ) {
				continue;
			}
			if ( self::SIZE === $orders ) {
				$next_page = $page + 1;
				break;
			}
			++$orders;
			[ $ids, $partial ] = self::attempts( $order );
			$retries += (int) ( count( $ids ) > 1 );
			$statuses = array();
			$approved = array();
			$mismatch = false;
			foreach ( $ids as $id ) {
				$tx = microtime( true ) < $deadline ? self::lookup( $id ) : null;
				$status = $tx['status'] ?? '';
				if ( ! in_array( $status, array( 'APPROVED', 'DECLINED', 'PENDING', 'VOIDED', 'ERROR' ), true ) ) {
					++$attempts['unavailable'];
					$partial = true;
					continue;
				}
				if ( ! empty( $tx['payment_link_id'] ) ) {
					++$attempts['payment_link'];
					$partial = true;
					continue;
				}
				if ( ! is_scalar( $tx['reference'] ?? null ) || (string) $tx['reference'] !== (string) $order->get_id()
					|| ( $tx['currency'] ?? '' ) !== $order->get_currency()
					|| ! is_numeric( $tx['amount_in_cents'] ?? null )
					|| (float) $tx['amount_in_cents'] !== round( (float) $order->get_total() * 100 ) ) {
					++$attempts['mismatch'];
					$mismatch = true;
					continue;
				}
				++$attempts[ $status ];
				$statuses[ $status ] = true;
				if ( 'APPROVED' === $status ) {
					$approved[] = $id;
				} elseif ( 'DECLINED' === $status ) {
					++$reasons[ self::decline_reason( $tx['status_message'] ?? null ) ];
				}
			}
			$incomplete += (int) $partial;
			$local_paid = $paid( $order );
			$group = match ( true ) {
				count( $approved ) > 1 => 'multiple_approved',
				$mismatch => 'mismatch',
				! $ids => 'no_id',
				! empty( $approved ) && ( ! $local_paid || $approved[0] !== $order->get_transaction_id() ) => 'approved_not_recorded',
				$partial => 'unknown',
				! empty( $approved ) => 'matched_paid',
				isset( $statuses['VOIDED'] ) => 'voided',
				$local_paid => 'mismatch',
				isset( $statuses['PENDING'] ) => 'pending',
				isset( $statuses['ERROR'] ) => 'error',
				isset( $statuses['DECLINED'] ) => 'declined',
				default => 'unknown',
			};
			++$totals[ $group ];
			$created = $order->get_date_created();
			foreach ( array( 'h24' => 86400, 'd7' => 604800 ) as $key => $age ) {
				if ( $created && $now - $created->getTimestamp() >= $age ) {
					++$age_groups[ $key ]['eligible'];
					if ( isset( $age_groups[ $key ][ $group ] ) ) {
						++$age_groups[ $key ][ $group ];
					}
				}
			}
			if ( 'no_id' === $group ) {
				$stage = $order->get_meta( '_bsc_wompi_receipt_stage', true );
				++$no_id_stages[ in_array( $stage, array( 'checkout', 'prepared' ), true ) ? $stage : 'unknown' ];
			}
		}
		return compact( 'orders', 'totals', 'attempts', 'reasons', 'incomplete', 'retries', 'next_page', 'no_id_stages', 'age_groups' )
			+ array( 'scope' => 'known_web_order_transactions_only' );
	}
}
