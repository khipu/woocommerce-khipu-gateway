<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Estado de las credenciales de Khipu en la tienda.
 *
 * - API key rechazada: cuando la API de Khipu dice que la API key no sirve, Khipu se deja
 *   de ofrecer y se avisa en el admin. Fuera del panel, la marca queda con dos rechazos
 *   separados por al menos un minuto: el primero solo se anota y se vuelve a consultar.
 *   Al guardar el panel la marca es inmediata. La marca vale solo para las credenciales
 *   con las que se hizo la llamada: si cambian (por el panel o por otra vía) deja de
 *   contar. Se vuelve a probar sola en segundo plano (cada 5 minutos durante la primera
 *   hora y después cada hora) y al guardar el panel.
 * - Llave (secret) desactualizada: cuando varias notificaciones seguidas llegan con una
 *   firma que no coincide, se avisa en el admin. Khipu sigue disponible.
 *
 * El ajuste «Habilitado» del comercio no se toca: al corregir la credencial, Khipu
 * vuelve tal como estaba.
 */
class WC_Khipu_Credentials
{
    /**
     * Marca de API key rechazada: array(
     *   'ts' => int (primer rechazo), 'last_ts' => int, 'code' => int, 'endpoint' => string,
     *   'fp' => string (huella de las credenciales rechazadas)).
     */
    const API_KEY_OPTION = 'woocommerce_khipu_api_key_rejected';

    /** Correo de API key rechazada ya enviado para una huella (se inserta una sola vez). */
    const API_KEY_MAIL_OPTION = 'woocommerce_khipu_api_key_rejected_mail';

    /** Firmas de notificación que no coincidieron, seguidas: array('count' => int, 'ts' => int). */
    const SIGNATURE_OPTION = 'woocommerce_khipu_signature_mismatch';

    /** Hora (epoch) de la última consulta a Khipu por una firma que no coincide. */
    const SIGNATURE_LOOKUP_OPTION = 'woocommerce_khipu_signature_lookup';

    /** Firmas seguidas que no coinciden antes de avisar en el admin. */
    const SIGNATURE_THRESHOLD = 3;

    /** Segundos mínimos entre dos firmas que cuentan (y se registran). */
    const SIGNATURE_MIN_INTERVAL = 60;

    /** Sin firmas nuevas que no coincidan durante este tiempo, el aviso deja de mostrarse. */
    const SIGNATURE_WARNING_TTL = 604800; // 7 días

    /**
     * Primer rechazo de la API key, todavía sin marca: array(
     *   'ts' => int, 'code' => int, 'endpoint' => string, 'fp' => string).
     */
    const API_KEY_PENDING_OPTION = 'woocommerce_khipu_api_key_pending';

    /** Segundos mínimos entre el primer rechazo y el que deja la marca. */
    const PENDING_MIN_INTERVAL = 60;

    /** Un primer rechazo sin un segundo durante este tiempo deja de contar. */
    const PENDING_TTL = 900;

    /** Cada cuánto se vuelve a probar sola una API key rechazada, pasada la primera hora. */
    const RECHECK_INTERVAL = 3600;

    /** Cada cuánto se prueba durante la primera hora de la marca. */
    const RECHECK_FIRST_INTERVAL = 300;

    /** Tiempo desde la marca en que la prueba se repite cada RECHECK_FIRST_INTERVAL. */
    const RECHECK_FAST_WINDOW = 3600;

    /** Acción en segundo plano (Action Scheduler) que vuelve a probar la API key rechazada. */
    const RECHECK_ACTION = 'khipu_recheck_api_key';

    /**
     * ¿Tienen el código y el cuerpo la forma de un rechazo de la API key? 401 (sin cuerpo o
     * con JSON), o 403 sin cuerpo o con el cuerpo «Forbidden» (una key mal escrita). Un 403
     * con otro cuerpo es otro motivo (por ejemplo, la cuenta no puede usar un medio de pago)
     * y no cuenta. Un rechazo no marca la API key por sí solo: antes se confirma con una
     * segunda consulta y, fuera del panel, con otra al menos un minuto después.
     *
     * @param int    $code
     * @param string $body
     * @return bool
     */
    public static function is_rejection($code, $body = '')
    {
        $code = (int) $code;
        $body = is_string($body) ? trim($body) : '';
        if (403 === $code) {
            return '' === $body || 0 === strcasecmp($body, 'Forbidden');
        }
        if (401 === $code) {
            return '' === $body || '{' === $body[0] || '[' === $body[0];
        }
        return false;
    }

    /**
     * Huella de un par de credenciales (no guarda la API key).
     *
     * @param string $receiver_id
     * @param string $api_key
     * @return string
     */
    public static function fingerprint($receiver_id, $api_key)
    {
        return substr(hash('sha256', (string) $receiver_id . '|' . (string) $api_key), 0, 16);
    }

    /** Huella de las credenciales guardadas ahora en el panel. */
    public static function current_fingerprint()
    {
        $settings = get_option('woocommerce_khipu_settings', array());
        if (!is_array($settings)) {
            $settings = array();
        }
        return self::fingerprint(
            isset($settings['receiver_id']) ? $settings['receiver_id'] : '',
            isset($settings['api_key']) ? $settings['api_key'] : ''
        );
    }

    /**
     * La marca vigente para las credenciales guardadas. Una marca de otras credenciales
     * (cambiaron por cualquier vía) se borra.
     *
     * @return array|null
     */
    public static function api_key_rejection()
    {
        $value = get_option(self::API_KEY_OPTION, null);
        if (!is_array($value)) {
            return null;
        }
        if (empty($value['fp']) || !hash_equals((string) $value['fp'], self::current_fingerprint())) {
            self::clear_api_key_rejection();
            return null;
        }
        return $value;
    }

    /** @return bool */
    public static function is_api_key_rejected()
    {
        return null !== self::api_key_rejection();
    }

    /**
     * Revisa una respuesta de la API y, si rechaza la API key, deja la marca para esas
     * credenciales.
     *
     * @param array|WP_Error $response    respuesta de wp_remote_*
     * @param string         $endpoint    ruta llamada, sin datos del cobrador (para el aviso y el log)
     * @param string         $receiver_id credenciales con las que se hizo la llamada
     * @param string         $api_key
     * @return bool true si la respuesta rechaza la API key
     */
    public static function check_response($response, $endpoint, $receiver_id, $api_key)
    {
        if (!self::response_rejects_api_key($response)) {
            return false;
        }
        self::mark_api_key_rejected((int) wp_remote_retrieve_response_code($response), $endpoint, self::fingerprint($receiver_id, $api_key));
        return true;
    }

    /**
     * ¿Rechaza la API key esta respuesta de la API? No deja ninguna marca.
     *
     * @param array|WP_Error $response respuesta de wp_remote_*
     * @return bool
     */
    public static function response_rejects_api_key($response)
    {
        if (is_wp_error($response)) {
            return false;
        }
        return self::is_rejection((int) wp_remote_retrieve_response_code($response), wp_remote_retrieve_body($response));
    }

    /**
     * El primer rechazo vigente de las credenciales guardadas, todavía sin marca. Uno de
     * otras credenciales o de hace más de PENDING_TTL se borra.
     *
     * @return array|null
     */
    public static function pending_rejection()
    {
        $value = get_option(self::API_KEY_PENDING_OPTION, null);
        if (!is_array($value)) {
            return null;
        }
        $age = time() - (isset($value['ts']) ? (int) $value['ts'] : 0);
        if (empty($value['fp']) || !hash_equals((string) $value['fp'], self::current_fingerprint()) || $age < 0 || $age > self::PENDING_TTL) {
            self::clear_pending_rejection();
            return null;
        }
        return $value;
    }

    /** Borra el primer rechazo anotado y, si no hay marca, la prueba que tenía agendada. */
    public static function clear_pending_rejection()
    {
        if (false === get_option(self::API_KEY_PENDING_OPTION, false)) {
            return;
        }
        delete_option(self::API_KEY_PENDING_OPTION);
        if (false === get_option(self::API_KEY_OPTION, false)) {
            self::unschedule_recheck();
        }
    }

    /**
     * Anota un rechazo de la API key hecho con estas credenciales. El primero no deja la
     * marca: queda anotado y se agenda una consulta para PENDING_MIN_INTERVAL después. La
     * marca queda con un rechazo que llega al menos PENDING_MIN_INTERVAL después del
     * primero, o si las credenciales ya estaban marcadas.
     *
     * @param int    $code
     * @param string $endpoint
     * @param string $fp huella de las credenciales con las que se hizo la llamada
     * @return bool true si la API key quedó marcada como rechazada
     */
    public static function note_rejection($code, $endpoint, $fp)
    {
        if (!hash_equals(self::current_fingerprint(), (string) $fp)) {
            return false;
        }
        if (self::is_api_key_rejected()) {
            self::mark_api_key_rejected($code, $endpoint, $fp);
            return true;
        }
        $pending = self::pending_rejection();
        if (null === $pending) {
            update_option(self::API_KEY_PENDING_OPTION, array(
                'ts'       => time(),
                'code'     => (int) $code,
                'endpoint' => (string) $endpoint,
                'fp'       => (string) $fp,
            ), false);
            if (function_exists('wc_get_logger')) {
                wc_get_logger()->warning(
                    sprintf('Khipu: la API respondió HTTP %d en %s; Khipu se sigue ofreciendo y la API key se vuelve a consultar en un minuto.', (int) $code, $endpoint),
                    array('source' => 'khipu')
                );
            }
            self::schedule_recheck(self::PENDING_MIN_INTERVAL);
            return false;
        }
        if (time() - (int) $pending['ts'] < self::PENDING_MIN_INTERVAL) {
            return false;
        }
        self::mark_api_key_rejected($code, $endpoint, $fp);
        return self::is_api_key_rejected();
    }

    /**
     * Segundos hasta la próxima prueba de una API key marcada: RECHECK_FIRST_INTERVAL
     * durante la primera hora de la marca y después RECHECK_INTERVAL.
     *
     * @param int $since hora (epoch) del primer rechazo de la marca
     * @return int
     */
    public static function recheck_delay($since)
    {
        $since = (int) $since;
        return ($since > 0 && (time() - $since) < self::RECHECK_FAST_WINDOW) ? self::RECHECK_FIRST_INTERVAL : self::RECHECK_INTERVAL;
    }

    /**
     * @param int    $code
     * @param string $endpoint
     * @param string $fp huella de las credenciales rechazadas
     */
    public static function mark_api_key_rejected($code, $endpoint, $fp)
    {
        // Una respuesta que llega tarde, de credenciales que ya se cambiaron, no marca nada.
        if (!hash_equals(self::current_fingerprint(), (string) $fp)) {
            return;
        }
        $now = time();
        $previous = get_option(self::API_KEY_OPTION, null);
        $same = is_array($previous) && isset($previous['fp']) && $previous['fp'] === $fp;
        $since = $same && !empty($previous['ts']) ? (int) $previous['ts'] : $now;
        // Con la marca, el primer rechazo anotado ya no hace falta.
        if (false !== get_option(self::API_KEY_PENDING_OPTION, false)) {
            delete_option(self::API_KEY_PENDING_OPTION);
        }
        update_option(self::API_KEY_OPTION, array(
            'ts'         => $since,
            'last_ts'    => $now,
            'code'       => (int) $code,
            'endpoint'   => (string) $endpoint,
            'fp'         => (string) $fp,
        ), true);
        if (function_exists('wc_get_logger')) {
            wc_get_logger()->error(
                sprintf('Khipu: la API respondió HTTP %d en %s; Khipu deja de ofrecerse hasta que la API acepte la API key.', (int) $code, $endpoint),
                array('source' => 'khipu')
            );
        }
        // El registro del correo es de otras credenciales: estas tienen su propio correo.
        $mailed = get_option(self::API_KEY_MAIL_OPTION, false);
        if (false !== $mailed && (string) $mailed !== (string) $fp) {
            delete_option(self::API_KEY_MAIL_OPTION);
        }
        if (self::claim_mail($fp)) {
            self::mail_api_key_rejected((int) $code);
        }
        // Una marca nueva descarta la prueba que hubiera agendada. Un rechazo más de las mismas
        // credenciales no corre la que ya está agendada.
        if (!$same) {
            self::unschedule_recheck();
        }
        self::schedule_recheck(self::recheck_delay($since));
    }

    public static function clear_api_key_rejection()
    {
        $had = false !== get_option(self::API_KEY_OPTION, false);
        if ($had) {
            delete_option(self::API_KEY_OPTION);
        }
        $had_pending = false !== get_option(self::API_KEY_PENDING_OPTION, false);
        if ($had_pending) {
            delete_option(self::API_KEY_PENDING_OPTION);
        }
        if (false !== get_option(self::API_KEY_MAIL_OPTION, false)) {
            delete_option(self::API_KEY_MAIL_OPTION);
        }
        if ($had || $had_pending) {
            self::unschedule_recheck();
        }
        if ($had && function_exists('wc_get_logger')) {
            wc_get_logger()->info('Khipu: la marca de API key rechazada se borró; Khipu vuelve a ofrecerse.', array('source' => 'khipu'));
        }
    }

    /** ¿Se puede usar Action Scheduler en este momento del request? */
    private static function scheduler_ready()
    {
        if (!function_exists('as_schedule_single_action') || !function_exists('as_get_scheduled_actions') || !function_exists('as_unschedule_all_actions')) {
            return false;
        }
        if (class_exists('ActionScheduler') && method_exists('ActionScheduler', 'is_initialized')) {
            return (bool) ActionScheduler::is_initialized();
        }
        return true;
    }

    /**
     * Agenda la próxima prueba de la API key, si no hay una pendiente. Sin Action Scheduler
     * no se agenda nada: una API key rechazada se vuelve a probar al guardar el panel, y un
     * primer rechazo, con la siguiente consulta del checkout.
     *
     * @param int $delay segundos hasta la prueba
     */
    public static function schedule_recheck($delay = self::RECHECK_INTERVAL)
    {
        if (!self::scheduler_ready()) {
            return;
        }
        $pending = as_get_scheduled_actions(array(
            'hook'     => self::RECHECK_ACTION,
            'group'    => 'khipu',
            'status'   => 'pending',
            'per_page' => 1,
        ), 'ids');
        if (!empty($pending)) {
            return;
        }
        as_schedule_single_action(time() + max(0, (int) $delay), self::RECHECK_ACTION, array(), 'khipu');
    }

    /** Cancela la prueba pendiente (la marca se borró). */
    public static function unschedule_recheck()
    {
        if (!self::scheduler_ready()) {
            return;
        }
        as_unschedule_all_actions(self::RECHECK_ACTION, array(), 'khipu');
    }

    /**
     * Inserta el registro del correo para esta huella; solo el request que lo inserta
     * manda el correo (INSERT IGNORE es atómico, a diferencia de leer y luego escribir).
     *
     * @param string $fp
     * @return bool
     */
    private static function claim_mail($fp)
    {
        global $wpdb;
        if (!isset($wpdb) || !is_object($wpdb)) {
            return false;
        }
        $inserted = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            self::API_KEY_MAIL_OPTION,
            (string) $fp
        ));
        wp_cache_delete('notoptions', 'options');
        wp_cache_delete(self::API_KEY_MAIL_OPTION, 'options');
        return 1 === (int) $inserted;
    }

    /**
     * ¿Tiene la cabecera la forma de una firma de Khipu? `t` en milisegundos, no del
     * futuro ni de hace más de 7 días (Khipu reintenta las notificaciones), y `s` un
     * HMAC-SHA256 en base64. Lo que no tiene esa forma no cuenta para el aviso.
     *
     * @param string $t
     * @param string $s
     * @return bool
     */
    public static function is_well_formed_signature($t, $s)
    {
        if (!preg_match('/^\d{13}$/', (string) $t) || !preg_match('#^[A-Za-z0-9+/]{43}=$#', (string) $s)) {
            return false;
        }
        // Los 10 primeros dígitos son los segundos (los 13 no caben en un entero de 32 bits).
        $seconds = (int) substr((string) $t, 0, 10);
        $now = time();
        return $seconds <= $now + 300 && $seconds >= $now - self::SIGNATURE_WARNING_TTL;
    }

    /**
     * Separa la cabecera X-Khipu-Signature («t=…,s=…»). Admite espacios y campos extra, y
     * toma el primer `t` y el primer `s`.
     *
     * @param mixed $header
     * @return array{t:string,s:string}
     */
    public static function signature_parts($header)
    {
        $parts = array('t' => '', 's' => '');
        if (!is_string($header)) {
            return $parts;
        }
        foreach (explode(',', $header) as $part) {
            $pair = explode('=', $part, 2);
            if (2 !== count($pair)) {
                continue;
            }
            $key = trim($pair[0]);
            if (isset($parts[$key]) && '' === $parts[$key]) {
                $parts[$key] = trim($pair[1]);
            }
        }
        return $parts;
    }

    /**
     * ¿Se podría contar ahora una firma que no coincide? No, si en el último minuto ya se
     * contó una o se consultó a Khipu por una. Se pregunta antes de mirar la notificación.
     *
     * @return bool
     */
    public static function can_count_signature_mismatch()
    {
        $value = get_option(self::SIGNATURE_OPTION, array());
        $now = time();
        $counted = is_array($value) && isset($value['ts']) ? (int) $value['ts'] : 0;
        $lookup = (int) get_option(self::SIGNATURE_LOOKUP_OPTION, 0);
        // Una hora de consulta en el futuro (reloj corregido) no bloquea.
        return !($counted > 0 && ($now - $counted) < self::SIGNATURE_MIN_INTERVAL)
            && !($lookup > 0 && $lookup <= $now && ($now - $lookup) < self::SIGNATURE_MIN_INTERVAL);
    }

    /**
     * Toma el turno para consultar a Khipu por una firma que no coincide: como mucho uno por
     * minuto, también entre peticiones simultáneas. La hora queda en una fila propia que se
     * cambia con un UPDATE condicionado; el turno es de la petición que cambia la fila. Se
     * toma antes de consultar, haya o no una firma que contar después. Una hora guardada
     * en el futuro (reloj corregido) no bloquea el turno.
     *
     * @return bool true si se puede consultar ahora
     */
    public static function claim_signature_lookup()
    {
        global $wpdb;
        if (!isset($wpdb) || !is_object($wpdb)) {
            return false;
        }
        $value = get_option(self::SIGNATURE_OPTION, array());
        $counted = is_array($value) && isset($value['ts']) ? (int) $value['ts'] : 0;
        $now = time();
        if ($counted > 0 && ($now - $counted) < self::SIGNATURE_MIN_INTERVAL) {
            return false;
        }
        $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '0', 'no')",
            self::SIGNATURE_LOOKUP_OPTION
        ));
        $changed = $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND (CAST(option_value AS UNSIGNED) <= %d OR CAST(option_value AS UNSIGNED) > %d)",
            (string) $now,
            self::SIGNATURE_LOOKUP_OPTION,
            $now - self::SIGNATURE_MIN_INTERVAL,
            $now
        ));
        wp_cache_delete('notoptions', 'options');
        wp_cache_delete(self::SIGNATURE_LOOKUP_OPTION, 'options');
        return 1 === (int) $changed;
    }

    /**
     * La notificación de un pago de la tienda llegó con una firma que no coincide con la
     * Llave. Cuenta como mucho una por minuto, y solo entonces escribe y registra.
     */
    public static function record_signature_mismatch()
    {
        $value = get_option(self::SIGNATURE_OPTION, array());
        $count = is_array($value) && isset($value['count']) ? (int) $value['count'] : 0;
        $ts = is_array($value) && isset($value['ts']) ? (int) $value['ts'] : 0;
        if ($ts > 0 && (time() - $ts) < self::SIGNATURE_MIN_INTERVAL) {
            return;
        }
        update_option(self::SIGNATURE_OPTION, array('count' => $count + 1, 'ts' => time()), false);
        if (function_exists('wc_get_logger')) {
            wc_get_logger()->warning(
                sprintf('Khipu webhook: la firma de la notificación no coincide con la Llave configurada (%d seguidas).', $count + 1),
                array('source' => 'khipu')
            );
        }
    }

    /** Una notificación llegó con la firma correcta, o se guardó el panel. */
    public static function record_signature_match()
    {
        if (false !== get_option(self::SIGNATURE_OPTION, false)) {
            delete_option(self::SIGNATURE_OPTION);
        }
    }

    /** @return array|null array('count', 'ts') si hay que avisar */
    public static function signature_warning()
    {
        $value = get_option(self::SIGNATURE_OPTION, null);
        if (!is_array($value) || !isset($value['count']) || (int) $value['count'] < self::SIGNATURE_THRESHOLD) {
            return null;
        }
        if (empty($value['ts']) || (time() - (int) $value['ts']) > self::SIGNATURE_WARNING_TTL) {
            return null;
        }
        return $value;
    }

    /**
     * Fija el código HTTP de la respuesta. WooCommerce ya envió su propio estado (200) antes
     * de llamar a la pasarela; con PHP-FPM/CGI http_response_code() no lo reemplaza (y desde
     * PHP 8.5 además avisa), así que se usa header() con la línea de estado.
     *
     * @param int $code
     */
    public static function send_status($code)
    {
        $file = '';
        $line = 0;
        if (headers_sent($file, $line)) {
            if (function_exists('wc_get_logger')) {
                wc_get_logger()->warning(
                    sprintf('Khipu webhook: no se pudo fijar HTTP %d porque la salida ya empezó en %s:%d.', (int) $code, $file, $line),
                    array('source' => 'khipu')
                );
            }
            return;
        }
        if (function_exists('status_header')) {
            status_header((int) $code);
            return;
        }
        $protocol = isset($_SERVER['SERVER_PROTOCOL']) && is_string($_SERVER['SERVER_PROTOCOL']) ? $_SERVER['SERVER_PROTOCOL'] : 'HTTP/1.1';
        header($protocol . ' ' . (int) $code, true, (int) $code);
    }

    /** URL del panel de Khipu (la fila visible es la de transferencia manual). */
    public static function settings_url()
    {
        return admin_url('admin.php?page=wc-settings&tab=checkout&section=' . WC_Gateway_khipu_regular_transfer::ID);
    }

    /** admin_notices: avisos que no se descartan mientras dure el problema. */
    public static function admin_notices()
    {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }
        $rejection = self::api_key_rejection();
        if (null !== $rejection) {
            ?>
            <div class="notice notice-error">
                <p>
                    <strong><?php esc_html_e('Khipu está deshabilitado en tu checkout', 'woocommerce-khipu-gateway'); ?></strong>:
                    <?php echo esc_html(sprintf(
                        /* translators: 1: fecha y hora, 2: código HTTP */
                        __('desde el %1$s la API de Khipu rechaza la API key configurada (HTTP %2$d). Revisa la API key en WooCommerce › Ajustes › Pagos › Khipu y guarda los cambios: Khipu vuelve a aparecer cuando la API la acepte.', 'woocommerce-khipu-gateway'),
                        wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) $rejection['ts']),
                        (int) $rejection['code']
                    )); ?>
                    <a href="<?php echo esc_url(self::settings_url()); ?>"><?php esc_html_e('Ir a la configuración de Khipu', 'woocommerce-khipu-gateway'); ?></a>
                </p>
            </div>
            <?php
        }
        $signature = self::signature_warning();
        if (null !== $signature) {
            ?>
            <div class="notice notice-warning">
                <p>
                    <strong><?php esc_html_e('Revisa la Llave de Khipu', 'woocommerce-khipu-gateway'); ?></strong>:
                    <?php echo esc_html(sprintf(
                        /* translators: %d: cantidad de notificaciones */
                        __('las últimas %d notificaciones de pago recibidas no coinciden con la Llave configurada. Si es tu caso, los pedidos pagados con Khipu pueden quedar pendientes: revisa que la Llave del panel sea la de tu cuenta de cobrador de Khipu y guarda los cambios.', 'woocommerce-khipu-gateway'),
                        (int) $signature['count']
                    )); ?>
                    <a href="<?php echo esc_url(self::settings_url()); ?>"><?php esc_html_e('Ir a la configuración de Khipu', 'woocommerce-khipu-gateway'); ?></a>
                </p>
            </div>
            <?php
        }
    }

    /**
     * Correo al comercio la primera vez que la API rechaza la API key. Va al destinatario
     * del correo «Nuevo pedido» de WooCommerce o, si no hay, al administrador. Un fallo
     * solo queda en el log.
     *
     * @param int $code
     */
    private static function mail_api_key_rejected($code)
    {
        try {
            $to = '';
            $new_order = get_option('woocommerce_new_order_settings', array());
            if (is_array($new_order) && !empty($new_order['recipient'])) {
                $to = (string) $new_order['recipient'];
            }
            if ('' === $to) {
                $to = (string) get_option('admin_email');
            }
            if ('' === $to) {
                return;
            }
            $subject = sprintf(
                /* translators: %s: nombre de la tienda */
                __('[%s] Khipu está deshabilitado en tu checkout', 'woocommerce-khipu-gateway'),
                wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES)
            );
            $message = sprintf(
                /* translators: 1: código HTTP, 2: URL de la configuración */
                __("La API de Khipu rechazó la API key configurada en tu tienda (HTTP %1\$d), así que Khipu dejó de aparecer en el checkout.\n\nPara volver a recibir pagos con Khipu, revisa que la API key sea una vigente de tu cuenta de Khipu (si no la tienes, crea una nueva), pégala en WooCommerce › Ajustes › Pagos › Khipu y guarda los cambios:\n%2\$s\n\nKhipu vuelve a aparecer en cuanto la API acepte la API key.", 'woocommerce-khipu-gateway'),
                $code,
                self::settings_url()
            );
            wp_mail($to, $subject, $message);
        } catch (\Throwable $e) {
            if (function_exists('wc_get_logger')) {
                wc_get_logger()->warning(sprintf('Khipu: no se pudo enviar el correo de API key rechazada: %s', $e->getMessage()), array('source' => 'khipu'));
            }
        }
    }
}
