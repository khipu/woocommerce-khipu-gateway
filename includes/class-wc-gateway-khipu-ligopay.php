<?php


if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * LigoPay (Perú). En modo Embebido se paga dentro de Khipu Web; en Redirección va a
 * ligopay_url. La fila se oculta sobre el corte en soles (WC_Khipu_Methods::PEN_SPLIT). Sin formulario propio: ver WC_Gateway_khipu_abstract.
 */
class WC_Gateway_khipu_ligopay extends WC_Gateway_khipu_abstract
{
    const ID = 'khipuligopay';
    const METHOD_ID = 'LIGOPAY';
    const URL_FIELD = 'ligopay_url';
}
