<?php

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Lógica pura de los medios de pago de Khipu (sin WordPress ni WooCommerce):
 * nombre legible de cada medio, título compuesto de la fila y selección del
 * admin (qué medios de la cuenta se ofrecen).
 */
class WC_Khipu_Methods
{
    private static $labels = array(
        'REGULAR_TRANSFER'    => 'Transferencia manual',
        'SIMPLIFIED_TRANSFER' => 'Transferencia simplificada',
        'LIGOPAY'             => 'LigoPay',
        'NAVE'                => 'Pago por QR',
    );

    /**
     * Medios que en modo Embebido se pagan dentro de Khipu Web (kws.js): la transferencia
     * simplificada y el QR (LigoPay en Perú, NAVE en Argentina). La transferencia manual
     * no está en Khipu Web (confirmado por Khipu): siempre va por redirección.
     */
    const KHIPU_WEB_METHODS = array('SIMPLIFIED_TRANSFER', 'LIGOPAY', 'NAVE');

    /**
     * Medios cuyo cobro se crea SIN `mandatory_payment_method`: la transferencia manual.
     * Hasta la 4.3.1 ningún cobro lo mandaba, y con REGULAR_TRANSFER obligatorio un cobro
     * de hasta 500 PEN (cuenta de Perú) queda en «No hay medios de pago disponibles». La
     * fila igual redirige a su propia dirección (transfer_url). Para volver a mandarlo en
     * esa fila basta con dejar array() acá.
     */
    const NO_MANDATORY_METHOD = array('REGULAR_TRANSFER');

    /**
     * Valor de `mandatory_payment_method` para el cobro de una fila, o null si el cobro
     * de ese medio se crea sin el parámetro (ver NO_MANDATORY_METHOD).
     *
     * @param mixed $method_id
     * @return string|null
     */
    public static function mandatory_method($method_id)
    {
        if (!is_string($method_id) || '' === $method_id || in_array($method_id, self::NO_MANDATORY_METHOD, true)) {
            return null;
        }
        return $method_id;
    }

    /**
     * Corte por monto en soles entre LigoPay y la transferencia manual. Khipu deja un solo
     * medio según el monto: hasta el corte, LigoPay (el tope de Ligo para sus QR, fijo y no
     * modificable); sobre el corte, la transferencia manual. Por eso cada fila se ofrece
     * solo de su lado del corte, tenga o no la cuenta el otro medio.
     *
     * Borde confirmado por Khipu: LigoPay hasta 500,00 inclusive (monto <= 500) y
     * transferencia manual sobre 500,00 (monto > 500).
     */
    const PEN_SPLIT = 500;
    const PEN_SPLIT_EXACT_IS_LIGOPAY = true; // true: 500,00 va por LigoPay; false: por transferencia manual

    /** Tope de LigoPay en soles (el mismo corte). Se mantiene el nombre por compatibilidad. */
    const LIGOPAY_MAX_PEN = self::PEN_SPLIT;

    /**
     * Si el medio se paga dentro de Khipu Web en modo Embebido.
     *
     * @param mixed $method_id
     * @return bool
     */
    public static function opens_in_khipu_web($method_id)
    {
        return is_string($method_id) && in_array($method_id, self::KHIPU_WEB_METHODS, true);
    }

    /**
     * Rango de montos en que se ofrece el medio en esa moneda, o null si no tiene límites.
     * Hoy solo en PEN: LigoPay hasta el corte y la transferencia manual desde el corte (ver
     * PEN_SPLIT). En CLP y ARS ningún medio tiene rango.
     *
     * @param mixed $method_id
     * @param mixed $currency
     * @return array{min:int|null,min_inclusive:bool,max:int|null,max_inclusive:bool}|null
     */
    public static function method_range($method_id, $currency)
    {
        if ('PEN' !== $currency) {
            return null;
        }
        if ('LIGOPAY' === $method_id) {
            return array('min' => null, 'min_inclusive' => true, 'max' => self::PEN_SPLIT, 'max_inclusive' => self::PEN_SPLIT_EXACT_IS_LIGOPAY);
        }
        if ('REGULAR_TRANSFER' === $method_id) {
            return array('min' => self::PEN_SPLIT, 'min_inclusive' => !self::PEN_SPLIT_EXACT_IS_LIGOPAY, 'max' => null, 'max_inclusive' => true);
        }
        return null;
    }

    /**
     * Si el total queda fuera del rango del medio. Se compara en céntimos para que 500,00
     * no caiga del otro lado por redondeo. Un total que no es un número no queda fuera de
     * nada: ante la duda la fila se muestra.
     *
     * @param mixed $method_id
     * @param mixed $currency
     * @param mixed $total
     * @return bool
     */
    public static function out_of_range($method_id, $currency, $total)
    {
        $range = self::method_range($method_id, $currency);
        if (null === $range || !is_numeric($total)) {
            return false;
        }
        $cents = (int) round(((float) $total) * 100);
        if (null !== $range['min']) {
            $min = (int) $range['min'] * 100;
            if ($range['min_inclusive'] ? $cents < $min : $cents <= $min) {
                return true;
            }
        }
        if (null !== $range['max']) {
            $max = (int) $range['max'] * 100;
            if ($range['max_inclusive'] ? $cents > $max : $cents >= $max) {
                return true;
            }
        }
        return false;
    }

    /**
     * Mensaje para quien llega a pagar con un total fuera del rango del medio, o '' si
     * el medio no tiene rango en esa moneda.
     *
     * @param mixed $method_id
     * @param mixed $currency
     * @return string
     */
    public static function range_message($method_id, $currency)
    {
        $range = self::method_range($method_id, $currency);
        if (null === $range) {
            return '';
        }
        $label = self::label($method_id);
        if (null !== $range['max']) {
            $when = ($range['max_inclusive'] ? 'de hasta ' : 'de menos de ') . $range['max'];
        } else {
            $when = ($range['min_inclusive'] ? 'desde ' : 'de más de ') . $range['min'];
        }
        return sprintf('%1$s solo permite pagos %2$s %3$s. Elige otro medio de pago.', $label, $when, $currency);
    }

    /**
     * El rango para el checkout de Blocks (lo usa canMakePayment en el navegador), o null.
     *
     * @param mixed $method_id
     * @return array|null
     */
    public static function blocks_range($method_id)
    {
        $range = self::method_range($method_id, 'PEN');
        return null === $range ? null : array_merge(array('currency' => 'PEN'), $range);
    }

    /**
     * Nombre legible del medio. Un medio que el plugin no conoce se muestra
     * con su id legible, para no esconderlo si Khipu suma uno nuevo.
     */
    public static function label($method_id)
    {
        $method_id = (string) $method_id;
        if (isset(self::$labels[$method_id])) {
            return self::$labels[$method_id];
        }
        return ucfirst(strtolower(str_replace('_', ' ', $method_id)));
    }

    /** País de los íconos según la moneda (CLP→cl, PEN→pe, ARS→ar). Otra moneda usa los de Chile. */
    const ICON_COUNTRIES = array('CLP' => 'cl', 'PEN' => 'pe', 'ARS' => 'ar');
    const ICON_DEFAULT_COUNTRY = 'cl';

    /**
     * Países con ícono propio de la transferencia simplificada. Perú y Argentina usan el ícono
     * antiguo.
     */
    const SIMPLIFIED_ICON_COUNTRIES = array('cl');
    const LEGACY_SIMPLIFIED_ICON = 'khipu-transferencia-simplificada.png';

    /**
     * @param mixed $currency
     * @return string cl, pe o ar
     */
    public static function icon_country($currency)
    {
        return isset(self::ICON_COUNTRIES[$currency]) ? self::ICON_COUNTRIES[$currency] : self::ICON_DEFAULT_COUNTRY;
    }

    /**
     * Archivo de assets/img con el ícono del medio para la moneda de la tienda ('' si no tiene).
     * Los QR son de un solo país: LigoPay (Perú) y NAVE (Argentina).
     *
     * @param mixed $method_id
     * @param mixed $currency
     * @return string
     */
    public static function icon_file($method_id, $currency)
    {
        $country = self::icon_country($currency);
        switch ($method_id) {
            case 'SIMPLIFIED_TRANSFER':
                return in_array($country, self::SIMPLIFIED_ICON_COUNTRIES, true)
                    ? 'khipu-tef-simplificada-' . $country . '.svg'
                    : self::LEGACY_SIMPLIFIED_ICON;
            case 'REGULAR_TRANSFER':
                return 'khipu-tef-manual-' . $country . '.svg';
            case 'LIGOPAY':
                return 'khipu-qr-pe.svg';
            case 'NAVE':
                return 'khipu-qr-ar.svg';
        }
        return '';
    }

    /**
     * Título de la fila del checkout: "{Título} - {Medio}".
     */
    public static function compose_title($title, $method_id)
    {
        $title = trim((string) $title);
        if ('' === $title) {
            $title = 'Khipu';
        }
        return $title . ' - ' . self::label($method_id);
    }

    /**
     * Si el admin marcó el medio. Un valor guardado que no es array significa
     * "nunca se guardó la selección": se ofrecen todos los medios de la cuenta.
     * Un array, aun vacío, es una selección explícita.
     *
     * @param string $method_id
     * @param mixed  $saved
     */
    public static function is_selected($method_id, $saved)
    {
        if (!is_array($saved)) {
            return true;
        }
        return in_array($method_id, $saved, true);
    }

    /**
     * Medios revisados: los que el comercio ya vio en la configuración del plugin. Un medio
     * que la cuenta de Khipu informa y que no está revisado no se ofrece en el checkout
     * hasta que el comercio lo habilite en el panel.
     *
     * El registro es array('receiver' => id de cobrador, 'ids' => string[]). Vale solo para
     * ese cobrador: con otras credenciales es como no tener registro.
     *
     * @param mixed $record
     * @param mixed $receiver_id
     * @return bool si hay registro válido para este cobrador
     */
    public static function has_review_record($record, $receiver_id)
    {
        return is_array($record) && isset($record['receiver'], $record['ids']) && is_array($record['ids'])
            && '' !== (string) $receiver_id && (string) $record['receiver'] === (string) $receiver_id;
    }

    /**
     * Si el medio está revisado. Sin registro para este cobrador todavía no se sabe y no se
     * oculta nada: el registro se crea en la primera lectura buena de la cuenta (ver
     * review_snapshot()), que es la misma lectura que decide qué medios hay.
     *
     * @param string $method_id
     * @param mixed  $record
     * @param mixed  $receiver_id
     * @return bool
     */
    public static function is_reviewed($method_id, $record, $receiver_id)
    {
        if (!self::has_review_record($record, $receiver_id)) {
            return true;
        }
        return in_array($method_id, $record['ids'], true);
    }

    /**
     * Registro inicial: todos los medios que la cuenta tiene en este momento cuentan como
     * revisados. Se usa una sola vez por cobrador: al actualizar desde 4.3.1 (lo que la
     * tienda ya ofrecía sigue ofreciéndose) y al guardar las credenciales por primera vez
     * (el comercio ve la lista en el panel apenas guarda).
     *
     * @param mixed    $receiver_id
     * @param string[] $account_ids
     * @return array
     */
    public static function review_snapshot($receiver_id, array $account_ids)
    {
        return array('receiver' => (string) $receiver_id, 'ids' => array_values(array_unique(array_map('strval', $account_ids))));
    }

    /**
     * Suma al registro los medios que el comercio vio en el panel. Nunca quita: un medio
     * que desaparece de la cuenta y vuelve sigue revisado.
     *
     * @param mixed    $record
     * @param mixed    $receiver_id
     * @param string[] $seen_ids
     * @return array
     */
    public static function add_reviewed($record, $receiver_id, array $seen_ids)
    {
        $ids = self::has_review_record($record, $receiver_id) ? $record['ids'] : array();
        foreach ($seen_ids as $id) {
            if (is_string($id) && '' !== $id && !in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }
        return array('receiver' => (string) $receiver_id, 'ids' => array_values($ids));
    }

    /**
     * Medios que la cuenta de cobro puede tener habilitados pero que no sirven para pagar
     * una compra: nunca se muestran. Sumar uno acá es todo lo que hace falta.
     */
    private static $excluded = array('DIRECT_DEBIT');

    /**
     * Si el medio nunca se ofrece (ver $excluded).
     *
     * @param mixed $method_id
     * @return bool
     */
    public static function is_excluded($method_id)
    {
        return in_array((string) $method_id, self::$excluded, true);
    }

    /**
     * Ids de los medios de la cuenta, sin repetir, sin los excluidos y en el orden de
     * visualización (ver sort_for_display(): simplificada primero, normal al final), que
     * es el que usan las casillas del panel y la selección guardada. Un medio que el plugin no conoce se incluye igual (aparece
     * en el panel); si no tiene pasarela, no genera ninguna fila.
     *
     * @param object|null $methods respuesta de GET /merchants/{id}/paymentMethods
     * @return string[]
     */
    public static function account_method_ids($methods)
    {
        $ids = array();
        if (is_object($methods) && !empty($methods->paymentMethods) && is_array($methods->paymentMethods)) {
            foreach ($methods->paymentMethods as $method) {
                if (!is_object($method) || !isset($method->id) || !is_scalar($method->id)) {
                    continue;
                }
                $id = (string) $method->id;
                if ('' === $id || self::is_excluded($id) || in_array($id, $ids, true)) {
                    continue;
                }
                $ids[] = $id;
            }
        }
        return self::sort_for_display($ids);
    }

    /**
     * Selección enviada por el formulario, limitada a los medios de la cuenta
     * y en el orden de la cuenta.
     *
     * @param mixed    $posted
     * @param string[] $account_ids
     * @return string[]
     */
    public static function normalize_selection($posted, array $account_ids)
    {
        if (!is_array($posted)) {
            return array();
        }
        $selected = array();
        foreach ($account_ids as $id) {
            if (in_array($id, $posted, true)) {
                $selected[] = $id;
            }
        }
        return $selected;
    }

    /**
     * Recorta un texto a un máximo de caracteres (contando multibyte) con elipsis.
     * Khipu rechaza el detalle del cobro (`body`) de más de 5120 caracteres.
     *
     * @param mixed $text
     * @param int   $max
     * @return string
     */
    public static function fit_text($text, $max)
    {
        if (!is_string($text)) {
            return '';
        }
        $max = (int) $max;
        if ($max <= 0) {
            return '';
        }
        if (function_exists('mb_strlen') && function_exists('mb_substr')) {
            return mb_strlen($text, 'UTF-8') <= $max ? $text : mb_substr($text, 0, $max - 1, 'UTF-8') . '…';
        }
        return strlen($text) <= $max ? $text : substr($text, 0, $max - 1) . '…';
    }

    /**
     * Si una URL es de Khipu: solo https y host khipu.com o un subdominio. Las URLs de
     * pago vienen de la API por TLS verificado, pero antes de redirigir al comprador se
     * comprueba igual (como hace el módulo de PrestaShop).
     *
     * @param mixed $url
     * @return bool
     */
    public static function is_khipu_url($url)
    {
        if (!is_string($url) || '' === $url) {
            return false;
        }
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return false;
        }
        if ('https' !== strtolower($parts['scheme'])) {
            return false;
        }
        $host = strtolower($parts['host']);
        return 'khipu.com' === $host || '.khipu.com' === substr($host, -10);
    }

    /**
     * Orden en que se muestran los medios de Khipu: la transferencia simplificada
     * siempre primero y la transferencia manual siempre al final; el resto (LigoPay,
     * QR, uno nuevo) conserva el orden recibido. Sin duplicados.
     *
     * Va acá (sin WordPress) para poder probarlo solo; quien lo aplica al registro de
     * pasarelas es woocommerce_gateway_khipu_sort_rows().
     *
     * @param string[] $method_ids
     * @return string[]
     */
    public static function sort_for_display(array $method_ids)
    {
        $ids = array_values(array_unique(array_map('strval', $method_ids)));
        $first = array();
        $middle = array();
        $last = array();
        foreach ($ids as $id) {
            if ('SIMPLIFIED_TRANSFER' === $id) {
                $first[] = $id;
            } elseif ('REGULAR_TRANSFER' === $id) {
                $last[] = $id;
            } else {
                $middle[] = $id;
            }
        }
        return array_merge($first, $middle, $last);
    }
}
