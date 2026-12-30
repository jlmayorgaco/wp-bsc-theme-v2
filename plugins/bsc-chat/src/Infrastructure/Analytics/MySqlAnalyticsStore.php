<?php
/**
 * MySQL persistence for closed analytics facts.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Analytics;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use wpdb;
use BSC\Chat\Ports\AnalyticsStore;

/** Stores only structured facts for the current site. */
final class MySqlAnalyticsStore implements AnalyticsStore {
	private const FIELDS = array(
		'episodes'     => 'id:u thread_id:u subject_key:h? channel:channel purpose:purpose started_at:t first_useful_at:t? first_bot_at:t? first_handoff_at:t? first_agent_at:t? resolved_at:t? outcome:outcome? playbook_version:token? expires_at:t',
		'signals'      => 'event_key:h episode_id:u? channel:channel object_key:h? parent_key:h? media_key:h? order_id:n? kind:kind actor:actor topic:topic? label_source:label? product_id:n? variation_id:n? order_item_id:n? units_delta:i? item_net_minor:i? currency:c? occurred_at:t received_at:t expires_at:t',
		'touches'      => 'touch_key:h episode_id:u? session_key:h? evidence:evidence account_id:token? ad_id:token? campaign_code:token? receipt_ref:h? occurred_at:t expires_at:t',
		'order_credit' => 'order_id:n model_version:token episode_id:u? touch_id:n? evidence:evidence assigned_at:t expires_at:t',
		'movements'    => 'evidence_key:h order_id:n kind:movement amount_minor:i currency:c effective_at:t received_at:t',
		'ad_day'       => 'account_id:token ad_id:token local_day:d timezone_name:zone currency:c adset_id:token campaign_id:token impressions:z clicks:z spend_minor:z synced_at:t',
	);
	private const ENUMS  = array(
		'channel'  => array( 'web', 'whatsapp', 'instagram', 'facebook', 'comment' ),
		'purpose'  => array( 'purchase', 'support', 'comment', 'other' ),
		'outcome'  => array( 'resolved', 'abandoned', 'handoff', 'open', 'other' ),
		'actor'    => array( 'customer', 'bot', 'agent', 'system' ),
		'label'    => array( 'rules', 'human', 'model' ),
		'topic'    => array( 'price', 'stock', 'shipping', 'payment', 'product', 'other' ),
		'evidence' => array( 'unknown', 'direct', 'session', 'verified', 'referral' ),
		'movement' => array( 'payment', 'refund', 'chargeback', 'reversal' ),
		'kind'     => array( 'message.in', 'reply.useful', 'handoff.requested', 'handoff.answered', 'thread.resolved', 'comment.created', 'comment.replied', 'comment.deleted', 'product.asked', 'stock.missed', 'offer.sent', 'objection.tagged', 'link.sent', 'cart.accepted', 'order.created', 'line.paid', 'line.refunded', 'workshop.attended', 'claim.opened' ),
	);
	private const TIME   = array(
		'episodes'     => 'started_at',
		'signals'      => 'occurred_at',
		'touches'      => 'occurred_at',
		'order_credit' => 'assigned_at',
		'movements'    => 'effective_at',
		'ad_day'       => 'local_day',
	);
	private const KEYS   = array(
		'episodes'     => array( 'id' ),
		'signals'      => array( 'event_key' ),
		'touches'      => array( 'touch_key' ),
		'order_credit' => array( 'order_id', 'model_version' ),
		'movements'    => array( 'evidence_key' ),
		'ad_day'       => array( 'account_id', 'ad_id', 'local_day' ),
	);

	/**
	 * Use the current site connection.
	 *
	 * @param wpdb $db Site database connection.
	 */
	public function __construct( private readonly wpdb $db ) {}

	/**
	 * Install and verify the six tables. DDL is resumable after interruption.
	 *
	 * @throws RuntimeException When installation or verification fails.
	 */
	public function migrate(): void {
		$definitions = require dirname( __DIR__, 3 ) . '/migrations/003_analytics.php';
		$database    = $this->db->get_var( 'SELECT DATABASE()' );
		if ( ! is_string( $database ) || '' === $database ) {
			throw new RuntimeException( 'Analytics database unavailable.' );
		}
		$lock = 'bsc_bi_' . substr( hash( 'sha256', $database . ':' . $this->db->prefix ), 0, 48 );
		if ( '1' !== (string) $this->db->get_var( $this->db->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) {
			throw new RuntimeException( 'Analytics migration lock unavailable.' );
		}
		try {
			foreach ( $definitions as $name => $definition ) {
				$table          = $this->table( $name );
				$sql_definition = preg_replace( '/^(UNIQUE KEY|KEY) ([a-z_]+) /m', '$1 `$2` ', $definition );
				$ddl            = "CREATE TABLE IF NOT EXISTS `{$table}` (\n{$sql_definition}\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
				if ( '1' !== (string) $this->db->get_var( $this->db->prepare( 'SELECT IS_USED_LOCK(%s) = CONNECTION_ID()', $lock ) ) || false === $this->db->query( $ddl ) ) {
					throw new RuntimeException( 'Analytics table creation failed.' );
				}
				$this->verify( $table, $definition );
			}
		} finally {
			$this->db->get_var( $this->db->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/**
	 * Resolve a validated table identifier.
	 *
	 * @param string $name Logical table.
	 * @throws InvalidArgumentException For an invalid identifier.
	 */
	private function table( string $name ): string {
		$table = $this->db->prefix . 'bsc_bi_' . $name;
		if ( ! isset( self::FIELDS[ $name ] ) || ! preg_match( '/^[A-Za-z0-9_]{1,64}$/D', $table ) ) {
			throw new InvalidArgumentException( 'Invalid analytics table.' );
		}
		return $table;
	}

	/**
	 * Check ordered indexes and columns against the trusted definition.
	 *
	 * @param string $table Validated identifier.
	 * @param string $definition Expected DDL body.
	 * @throws RuntimeException If the schema differs.
	 */
	private function verify( string $table, string $definition ): void {
		$columns          = $this->db->get_results( "SHOW FULL COLUMNS FROM `{$table}`", ARRAY_A );
		$indexes          = $this->db->get_results( "SHOW INDEX FROM `{$table}`", ARRAY_A );
		$expected_columns = array();
		$expected_indexes = array();
		foreach ( explode( "\n", $definition ) as $line ) {
			$line = trim( $line, " \t\r," );
			if ( preg_match( '/^(PRIMARY KEY|UNIQUE KEY|KEY)(?: ([a-z_]+))? \(([a-z_,]+)\)$/', $line, $m ) ) {
				$expected_indexes[ 'PRIMARY KEY' === $m[1] ? 'PRIMARY' : $m[2] ] = array( 'KEY' !== $m[1], explode( ',', $m[3] ) );
			} elseif ( preg_match( '/^([a-z_]+) ((?:CHAR|VARCHAR|BINARY|BIGINT|INT|DATETIME|DATE)(?:\([0-9]+\))?(?: UNSIGNED)?)(.*)$/', $line, $m ) ) {
				$expected_columns[ $m[1] ] = array( strtolower( $m[2] ), ! str_contains( $m[3], 'NOT NULL' ), str_contains( $m[3], 'AUTO_INCREMENT' ) );
			}
		}
		$actual_columns = array();
		foreach ( $columns as $column ) {
			$type                               = preg_replace( '/\b(bigint|int)\([0-9]+\)/', '$1', strtolower( $column['Type'] ) );
			$actual_columns[ $column['Field'] ] = array( $type, 'YES' === $column['Null'], str_contains( $column['Extra'], 'auto_increment' ) );
		}
		$actual_indexes = array();
		foreach ( $indexes as $index ) {
			if ( null !== $index['Sub_part'] ) {
				throw new RuntimeException( 'Analytics index differs.' );
			}
			$actual_indexes[ $index['Key_name'] ][0]                                     = '0' === (string) $index['Non_unique'];
			$actual_indexes[ $index['Key_name'] ][1][ (int) $index['Seq_in_index'] - 1 ] = $index['Column_name'];
		}
		ksort( $expected_indexes );
		ksort( $actual_indexes );
		if ( $expected_columns !== $actual_columns || $expected_indexes !== $actual_indexes ) {
			throw new RuntimeException( 'Analytics schema differs.' );
		}
	}

	/**
	 * Validate and persist a fact. Facts are immutable except credits, episodes and ad snapshots.
	 *
	 * @param string              $table Logical table.
	 * @param array<string,mixed> $fact Closed fields.
	 * @throws InvalidArgumentException For invalid input.
	 * @throws RuntimeException For storage failure or conflicting facts.
	 */
	public function put( string $table, array $fact ): void {
		$name   = $this->table( $table );
		$fields = array();
		$values = array();
		foreach ( explode( ' ', self::FIELDS[ $table ] ) as $spec ) {
			list( $field, $type ) = explode( ':', $spec );
			if ( ! array_key_exists( $field, $fact ) ) {
				if ( str_ends_with( $type, '?' ) ) {
					continue;
				}
				throw new InvalidArgumentException( 'Missing analytics field.' );
			}
			$value = $fact[ $field ];
			if ( null === $value && str_ends_with( $type, '?' ) ) {
				$literal = 'NULL';
			} else {
				$literal = $this->literal( rtrim( $type, '?' ), $value );
			}
			$fields[] = $field;
			$values[] = $literal;
		}
		if ( array_diff( array_keys( $fact ), $fields ) ) {
			throw new InvalidArgumentException( 'Unexpected analytics field.' );
		}
		if ( 'signals' === $table && isset( $fact['item_net_minor'] ) && ! isset( $fact['currency'] ) ) {
			throw new InvalidArgumentException( 'Line currency required.' );
		}
		$updates = array();
		$mutable = in_array( $table, array( 'episodes', 'order_credit', 'ad_day' ), true );
		foreach ( $fields as $field ) {
			if ( $mutable && ! in_array( $field, self::KEYS[ $table ], true ) ) {
				$updates[] = 'episodes' === $table
					? "`{$field}` = IF(id = VALUES(id), VALUES(`{$field}`), `{$field}`)"
					: "`{$field}` = VALUES(`{$field}`)";
			}
		}
		if ( ! $updates ) {
			$field     = self::KEYS[ $table ][0];
			$updates[] = "`{$field}` = `{$field}`";
		}
		$sql = "INSERT INTO `{$name}` (`" . implode( '`,`', $fields ) . '`) VALUES (' . implode( ',', $values ) . ') ON DUPLICATE KEY UPDATE ' . implode( ',', $updates );
		if ( false === $this->db->query( $sql ) ) {
			throw new RuntimeException( 'Analytics write failed.' );
		}
		if ( ! $mutable || 'episodes' === $table ) {
			$conditions = array();
			foreach ( $fields as $index => $field ) {
				$conditions[] = "`{$field}` <=> " . $values[ $index ];
			}
			if ( '1' !== (string) $this->db->get_var( "SELECT COUNT(*) FROM `{$name}` WHERE " . implode( ' AND ', $conditions ) ) ) {
				throw new RuntimeException( 'Conflicting analytics fact.' );
			}
		}
	}

	/**
	 * Encode a validated scalar as a SQL literal.
	 *
	 * @param string $type Field type.
	 * @param mixed  $value Input value.
	 * @throws InvalidArgumentException For invalid values.
	 */
	private function literal( string $type, mixed $value ): string {
		if ( in_array( $type, array( 'n', 'i', 'z' ), true ) ) {
			if ( ! is_int( $value ) || ( 'n' === $type && $value < 1 ) || ( 'z' === $type && $value < 0 ) ) {
				throw new InvalidArgumentException( 'Invalid analytics number.' );
			}
			return (string) $value;
		}
		if ( ! is_string( $value ) ) {
			throw new InvalidArgumentException( 'Invalid analytics value.' );
		}
		if ( 'h' === $type ) {
			if ( ! preg_match( '/^[a-f0-9]{64}$/D', $value ) ) {
				throw new InvalidArgumentException( 'Invalid analytics digest.' );
			}
			return $this->db->prepare( 'UNHEX(%s)', $value );
		}
		if ( 't' === $type || 'd' === $type ) {
			$format = 't' === $type ? 'Y-m-d H:i:s.u' : 'Y-m-d';
			$date   = DateTimeImmutable::createFromFormat( '!' . $format, $value, new DateTimeZone( 'UTC' ) );
			if ( false === $date || $date->format( $format ) !== $value || (int) $date->format( 'Y' ) < 1000 ) {
				throw new InvalidArgumentException( 'Invalid analytics date.' );
			}
		} elseif ( 'u' === $type ) {
			if ( ! preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D', $value ) ) {
				throw new InvalidArgumentException( 'Invalid analytics identifier.' );
			}
		} elseif ( 'c' === $type ) {
			if ( ! in_array( $value, array( 'COP', 'USD', 'EUR' ), true ) ) {
				throw new InvalidArgumentException( 'Unsupported analytics currency.' );
			}
		} elseif ( 'token' === $type ) {
			if ( ! preg_match( '/^[A-Za-z0-9_-]{1,24}$/D', $value ) ) {
				throw new InvalidArgumentException( 'Invalid analytics code.' );
			}
		} elseif ( 'zone' === $type ) {
			if ( ! in_array( $value, DateTimeZone::listIdentifiers( DateTimeZone::ALL_WITH_BC ), true ) ) {
				throw new InvalidArgumentException( 'Invalid analytics timezone.' );
			}
		} elseif ( ! isset( self::ENUMS[ $type ] ) || ! in_array( $value, self::ENUMS[ $type ], true ) ) {
			throw new InvalidArgumentException( 'Invalid analytics category.' );
		}
		return $this->db->prepare( '%s', $value );
	}

	/**
	 * Read a bounded period without exposing binary pseudonyms.
	 *
	 * @param string      $table Logical table.
	 * @param string      $from Inclusive start.
	 * @param string      $until Exclusive end.
	 * @param string|null $episode_id Episode filter.
	 * @param int|null    $variation_id Variation filter.
	 * @param string|null $model_version Credit model filter.
	 * @return array<int,array<string,mixed>>
	 * @throws InvalidArgumentException For invalid filters.
	 * @throws RuntimeException For query failures.
	 */
	public function read( string $table, string $from, string $until, ?string $episode_id = null, ?int $variation_id = null, ?string $model_version = null ): array {
		$name  = $this->table( $table );
		$type  = 'ad_day' === $table ? 'd' : 't';
		$start = $this->literal( $type, $from );
		$end   = $this->literal( $type, $until );
		if ( $from >= $until || ( null !== $episode_id && ! in_array( $table, array( 'episodes', 'signals', 'touches', 'order_credit' ), true ) )
			|| ( null !== $variation_id && 'signals' !== $table ) || ( 'order_credit' === $table ) !== ( null !== $model_version ) ) {
			throw new InvalidArgumentException( 'Invalid analytics filters.' );
		}
		$time  = self::TIME[ $table ];
		$where = array( "`{$time}` >= {$start}", "`{$time}` < {$end}" );
		if ( null !== $episode_id ) {
			$field   = 'episodes' === $table ? 'id' : 'episode_id';
			$where[] = "`{$field}` = " . $this->literal( 'u', $episode_id );
		}
		if ( null !== $variation_id ) {
			$where[] = '`variation_id` = ' . $this->literal( 'n', $variation_id );
		}
		if ( null !== $model_version ) {
			$where[] = '`model_version` = ' . $this->literal( 'token', $model_version );
		}
		$fields = array();
		foreach ( explode( ' ', self::FIELDS[ $table ] ) as $spec ) {
			list( $field, $field_type ) = explode( ':', $spec );
			if ( 'h' === rtrim( $field_type, '?' ) ) {
				continue;
			}
			$fields[] = "`{$field}`";
		}
		$rows = $this->db->get_results( 'SELECT ' . implode( ',', $fields ) . " FROM `{$name}` WHERE " . implode( ' AND ', $where ) . " ORDER BY `{$time}`", ARRAY_A );
		if ( '' !== $this->db->last_error ) {
			throw new RuntimeException( 'Analytics read failed.' );
		}
		return $rows;
	}

	/**
	 * Remove expired analytical links and signals. Never delete movements or spend.
	 *
	 * @param string $now UTC cutoff.
	 * @throws RuntimeException For storage failure.
	 */
	public function purge( string $now ): void {
		$cutoff = $this->literal( 't', $now );
		foreach ( array( 'order_credit', 'touches', 'signals', 'episodes' ) as $table ) {
			$name = $this->table( $table );
			if ( false === $this->db->query( "DELETE FROM `{$name}` WHERE expires_at <= {$cutoff}" ) ) {
				throw new RuntimeException( 'Analytics purge failed.' );
			}
		}
	}
}
