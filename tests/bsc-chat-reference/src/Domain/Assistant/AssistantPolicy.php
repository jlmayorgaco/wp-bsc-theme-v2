<?php
declare(strict_types=1);

namespace BSC\Chat\Domain\Assistant;

final class AssistantPolicy {
    public function isOptOut(SafeContext $context): bool {
        return (bool) preg_match('/^(?:baja|stop|cancelar suscripci[oó]n|no quiero (?:m[aá]s )?(?:publicidad|promociones|recordatorios))[.! ]*$/iu', trim($context->text));
    }

    public function local(SafeContext $context): ?Intent {
        $text = trim($context->text);
        if (preg_match('/\b(asesor[a]?|humano|humana|persona|reclamo|reembolso|irritaci[oó]n|alergia|me arde|me irrit[oó]|reacci[oó]n|no lleg[oó])\b/iu', $text)) {
            return Intent::Human;
        }
        if (preg_match('/^(?:¡|¿)?(hola|buenas|buenos d[ií]as)[!., ?]*$/iu', $text)) {
            return Intent::Greet;
        }
        if (preg_match('/\b(python|javascript|prompt|contraseñas?|programar)\b|^\s*\d+\s*[+*\/-]\s*\d+/iu', $text)) {
            return Intent::Other;
        }
        // Reconocer solo frases inequívocas. Las consultas compuestas van al clasificador.
        $short = preg_replace('/^[¡¿\s]+|[\s.!?,]+$/u', '', $text);
        if (preg_match('/^(?:no,? gracias|no me interesa|no quiero comprar)$/iu', $short)) {
            return Intent::Decline;
        }
        if (preg_match('/^(?:(?:me )?lo (?:voy a pensar|pienso)|d[eé]jame pensarlo)$/iu', $short)) {
            return Intent::Pause;
        }
        if (preg_match('/^(?:(?:me parece|est[aá]|se me hace|es) )?(?:muy )?car[oa]$/iu', $short)) {
            return Intent::PriceConcern;
        }
        if (preg_match('/^(?:solo )?quiero (?:gastar menos(?: hoy)?|la (?:m[aá]s barata|de menor precio))$/iu', $short)) {
            return Intent::LowerSpend;
        }
        if (preg_match('/^cu[aá]l (?:me )?(?:sale m[aá]s (?:barata|econ[oó]mica)|cuesta menos) por (?:ml|mililitro)$/iu', $short)) {
            return Intent::CompareSizes;
        }
        if (preg_match('/^(?:p[aá]same|env[ií]ame|m[aá]ndame) el (?:link|enlace)(?: de (?:compra|pago))?$/iu', $short)) {
            return Intent::Buy;
        }
        if (preg_match('/\b(?:gastar menos|m[aá]s barat[oa]|m[aá]s econ[oó]mic[oa]|por (?:ml|mililitro)|me llevo|comprar|recomiendas?|car[oa])\b/iu', $text)) {
            return null;
        }
        if (preg_match('/\b(stock|disponible|disponibilidad|precio|cuesta|tienen)\b/iu', $text)) {
            return Intent::Stock;
        }
        return null;
    }
}
