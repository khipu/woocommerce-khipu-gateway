<?php


if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Pago por QR (Argentina, medio NAVE de Khipu). En modo Embebido se paga dentro de
 * Khipu Web; en Redirección va a nave_url. Sin ícono propio. Sin formulario propio: ver WC_Gateway_khipu_abstract.
 */
class WC_Gateway_khipu_nave extends WC_Gateway_khipu_abstract
{
    const ID = 'khipunave';
    const METHOD_ID = 'NAVE';
    const URL_FIELD = 'nave_url';
}
