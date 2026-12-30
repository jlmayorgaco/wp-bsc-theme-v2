<?php
/**
 * Registro de autorización voluntaria.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Outreach;

use BSC\Chat\Domain\Outreach\Consent;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ConsentStore;
use Closure;
use InvalidArgumentException;
use SensitiveParameter;

/** Solo lo invoca una fuente confiable de aceptación explícita. */
final class RecordConsent {
	/**
	 * Verificador de eventos de aceptación de la fuente autorizada.
	 *
	 * @var Closure
	 */
	private readonly Closure $verify_explicit_opt_in;

	/**
	 * Recibe la fuente de verificación de aceptación.
	 *
	 * @param ConsentStore $store Historial.
	 * @param Clock        $clock Reloj.
	 * @param callable     $verify_explicit_opt_in Verifica evento, identidad, cuenta, canal, finalidad, texto y versión exactos.
	 */
	public function __construct( private readonly ConsentStore $store, private readonly Clock $clock, callable $verify_explicit_opt_in ) {
		$this->verify_explicit_opt_in = Closure::fromCallable( $verify_explicit_opt_in );
	}

	/**
	 * Registra aceptación explícita con el texto mostrado como evidencia.
	 *
	 * @param array{thread_id:string,identity_id:string,account:string,channel:string,team:int} $scope Ámbito verificado.
	 * @param string                                                                            $purpose Finalidad aceptada.
	 * @param string                                                                            $policy_version Versión del texto.
	 * @param string                                                                            $text Texto mostrado al aceptar.
	 * @param string                                                                            $evidence Referencia privada de aceptación verificada.
	 * @throws InvalidArgumentException Si falta evidencia.
	 */
	public function handle( array $scope, string $purpose, string $policy_version, #[SensitiveParameter] string $text, #[SensitiveParameter] string $evidence ): Consent {
		if ( '' === trim( $text ) || '' === trim( $evidence ) || strlen( $text ) > 8192 || strlen( $evidence ) > 8192
			|| true !== ( $this->verify_explicit_opt_in )( $scope, $purpose, $policy_version, $text, $evidence ) ) {
			throw new InvalidArgumentException( 'explicit_evidence_required' );
		}
		return $this->store->transaction(
			function () use ( $scope, $purpose, $policy_version, $text, $evidence ): Consent {
				$last = $this->store->latest( $scope, $purpose );
				$next = new Consent( $scope['identity_id'], $scope['channel'], $purpose, ( $last->version ?? 0 ) + 1, 'granted', 'explicit_opt_in', $policy_version, $this->clock->now() );
				$this->store->append( $scope, $next, strlen( $text ) . ':' . $text . $evidence );
				return $next;
			}
		);
	}
}
