<?php
/**
 * TranscriptionFailure.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

/** Motivos cerrados por los que una nota de voz no llega a texto. Ninguno lleva datos del cliente. */
enum TranscriptionFailure: string {
	case Disabled         = 'disabled';
	case NoBudget         = 'no_budget';
	case TooLong          = 'too_long';
	case TooLarge         = 'too_large';
	case BadFormat        = 'bad_format';
	case BadHost          = 'bad_host';
	case Redirect         = 'redirect';
	case FetchFailed      = 'fetch_failed';
	case Unauthorized     = 'unauthorized';
	case RateLimited      = 'rate_limited';
	case Timeout          = 'timeout';
	case ProviderError    = 'provider_error';
	case BadResponse      = 'bad_response';
	case Empty            = 'empty';
	case LowConfidence    = 'low_confidence';
	case LanguageMismatch = 'language_mismatch';
}
