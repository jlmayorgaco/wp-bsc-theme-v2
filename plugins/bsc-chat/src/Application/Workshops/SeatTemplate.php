<?php
/**
 * Plantilla de WhatsApp del aviso de cupo: lo que se declara para que Meta la apruebe (FIN02).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Workshops;

/**
 * Declaración de la plantilla `workshop_seat_available`. Solo se usa si Meta la aprobó y figura en la configuración de plantillas
 * aprobadas; mientras no, un aviso fuera de las 24 h de WhatsApp no sale y queda `template_not_approved`.
 *
 * Es de categoría UTILITY (un aviso que la clienta pidió), por eso viaja con la finalidad `service`. No promete cupo.
 */
final class SeatTemplate {
	/** Nombre exacto en Meta. */
	public const NAME = 'workshop_seat_available';
	/** Categoría que se pide a Meta. */
	public const CATEGORY = 'UTILITY';
	/** Finalidad de la política de salida que la respalda. */
	public const PURPOSE = 'service';
	/** Variables del cuerpo, en el orden de {{1}} y {{2}}. */
	public const VARIABLES = array( 'workshop', 'slot' );
	/** Cuerpo propuesto, para quien la registre en Meta. */
	public const BODY = 'Hola, pediste que te avisáramos si se liberaba un cupo. Hay lugar en {{1}} ({{2}}). No apartamos cupo: si lo quieres, reserva y paga cuanto antes desde el enlace del taller.';
}
