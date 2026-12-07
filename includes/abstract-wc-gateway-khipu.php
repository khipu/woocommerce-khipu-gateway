<?php

if ( ! defined( 'ABSPATH' ) ) { exit; }

abstract class WC_Gateway_khipu_abstract extends WC_Payment_Gateway
{
    const PLUGIN_VERSION = '4.3.3';
    const API_VERSION = '3.0';

    /** Opción de WordPress compartida por todas las pasarelas Khipu (un solo panel). */
    const SETTINGS_OPTION = 'woocommerce_khipu_settings';
    /** Configuración por pasarela de las versiones anteriores a 4.3.0 (ver delete_legacy_settings()). */
    /**
     * Opciones de versiones anteriores con credenciales en texto plano que el plugin ya no lee:
     * por pasarela en 4.1–4.2; las globales de 3.0–3.1; y las de las pasarelas que existieron
     * antes de 3.0 (khipubacs, khipumanual, khipupayme, khipuwebpay). La de la pasarela `khipu`
     * de antes de 3.2 es la misma opción que se usa hoy (`woocommerce_khipu_settings`).
     */
    const LEGACY_SETTINGS_OPTIONS = array(
        'woocommerce_khipusimplifiedtransfer_settings',
        'woocommerce_khipuregulartransfer_settings',
        'woocommerce_gateway_khipu_receiver_id',
        'woocommerce_gateway_khipu_secret',
        'woocommerce_khipubacs_settings',
        'woocommerce_khipumanual_settings',
        'woocommerce_khipupayme_settings',
        'woocommerce_khipuwebpay_settings',
    );
    const LEGACY_CLEANED_OPTION = 'woocommerce_khipu_legacy_cleaned';

    /** Tope del cuerpo de una notificación: las de Khipu pesan menos de 2 KB. */
    const NOTIFICATION_MAX_BYTES = 65536;

    /** Máximo que acepta Khipu en el detalle del cobro (`body`). */
    const PAYMENT_BODY_MAX_CHARS = 5120;

    /**
     * La única lista de pasarelas Khipu, en orden de registro. La usan el webhook
     * (un pedido de otra pasarela no se concilia) y el orden de las filas. Un medio
     * nuevo se suma acá y en la reversa (WC_Khipu_Refund_Admin::ELIGIBLE_GATEWAYS).
     */
    const GATEWAY_IDS = array(
        WC_Gateway_khipu_simplified_transfer::ID,
        WC_Gateway_khipu_regular_transfer::ID,
        WC_Gateway_khipu_ligopay::ID,
        WC_Gateway_khipu_nave::ID,
    );

    public $notify_url;
    public $receiver_id;
    public $secret;
    public $api_key;
    public $after_payment_status;

    /**
     * Imagen de assets/img que se muestra junto al medio ('' = sin ícono).
     */
    const ICON_FILE = '';

    /**
     * Cada subclase define ID, METHOD_ID (medio de Khipu) y URL_FIELD (clave de
     * la URL del medio en la respuesta de POST /payments).
     */
    public function __construct()
    {
        $this->id = static::ID;
        $this->has_fields = false;
        $this->method_title = __('Khipu', 'woocommerce-khipu-gateway');
        $this->method_description = __('Acepte pagos con Khipu. Un solo panel para todos los medios de pago de su cuenta.', 'woocommerce-khipu-gateway');
        $this->notify_url = add_query_arg('wc-api', 'WC_Gateway_' . $this->id, home_url('/'));

        $this->init_form_fields();
        $this->init_settings();
        $this->title = WC_Khipu_Methods::compose_title($this->get_option('title'), static::METHOD_ID);
        $this->description = $this->get_option('description');
        $this->receiver_id = $this->get_option('receiver_id');
        $this->secret = $this->get_option('secret');
        $this->api_key = $this->get_option('api_key');
        $this->icon = $this->get_payment_method_icon(static::METHOD_ID);
        $this->after_payment_status = $this->get_option('after_payment_status');

        add_action('woocommerce_receipt_' . $this->id, array($this, 'receipt_page'));
        add_action('woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'process_admin_options'));

        // Payment listener/API hook
        add_action('woocommerce_api_wc_gateway_' . $this->id, array($this, 'check_ipn_response'));

    }

    /**
     * «Habilitado» (la opción compartida, lo que el comercio enciende y apaga en Ajustes →
     * Pagos) es una cosa; «disponible en el checkout» es otra: además hace falta que la
     * cuenta tenga este medio y que esté marcado en el panel. Antes el constructor
     * apagaba la pasarela cuando su medio faltaba, y como la anfitriona (transferencia
     * normal) es la única fila que ve el admin, con una cuenta sin ese medio la fila salía
     * «inactiva» y el botón de encender apagaba Khipu entero.
     */
    public function is_available()
    {
        return $this->is_offered() && !$this->out_of_amount_range();
    }

    /**
     * La pasarela está encendida y la cuenta tiene el medio, sin mirar el total del
     * carrito. Blocks la usa para registrar la fila: ahí el total cambia sin recargar la
     * página, y el rango de montos lo aplican el JS (canMakePayment) y is_available().
     */
    public function is_offered()
    {
        // Con la API key rechazada no se ofrece Khipu ni se consulta la API (ver WC_Khipu_Credentials).
        if (WC_Khipu_Credentials::is_api_key_rejected()) {
            return false;
        }
        return parent::is_available() && $this->is_valid_for_use();
    }

    /**
     * El total a pagar queda fuera del rango de montos del medio (en PEN: LigoPay hasta el
     * corte y transferencia normal desde el corte; ver WC_Khipu_Methods::PEN_SPLIT).
     * get_order_total() entrega el total del carrito o, en la página de pago de un pedido,
     * el del pedido. Sin carrito (admin, REST) no hay total que mirar y la fila no se
     * oculta; WooCommerce tampoco consulta el total en ese caso.
     */
    protected function out_of_amount_range()
    {
        // Misma fuente que process_payment(): en «Pagar pedido» manda el pedido (su moneda y su
        // total); en el checkout, el carrito con la moneda de la tienda.
        $order_id = function_exists('get_query_var') ? absint(get_query_var('order-pay')) : 0;
        $order = $order_id ? wc_get_order($order_id) : false;
        if ($order instanceof WC_Order) {
            return WC_Khipu_Methods::out_of_range(static::METHOD_ID, $order->get_currency(), $order->get_total());
        }
        $currency = get_woocommerce_currency();
        if (null === WC_Khipu_Methods::method_range(static::METHOD_ID, $currency) || !WC()->cart) {
            return false;
        }
        return WC_Khipu_Methods::out_of_range(static::METHOD_ID, $currency, $this->get_order_total());
    }

    /**
     * Sin credenciales, WooCommerce muestra «Finalizar configuración» en vez de un
     * interruptor y lleva al panel al intentar activar la pasarela desde el listado.
     */
    public function needs_setup()
    {
        return !$this->is_configured();
    }

    /**
     * Las tres pasarelas leen y guardan en la misma opción.
     */
    public function get_option_key()
    {
        return self::SETTINGS_OPTION;
    }

    /**
     * El embebido abre Khipu Web, que cubre la transferencia simplificada y el QR
     * (LigoPay, NAVE). Está disponible si la cuenta ofrece al menos uno de esos medios;
     * que la fila esté marcada o no en "Medios de pago a mostrar" no importa. Con solo
     * transferencia normal no hay nada que embeber.
     */
    public function embedded_available()
    {
        $ok = $this->is_configured()
            && self::methods_include_any($this->get_payment_methods(), WC_Khipu_Methods::KHIPU_WEB_METHODS);
        return (bool) apply_filters('woocommerce_khipu_embedded_available', $ok);
    }

    /**
     * Sin ningún medio de Khipu Web en la cuenta el modo se fuerza a redirección, sin
     * importar lo guardado.
     */
    public function get_option($key, $empty_value = null)
    {
        if ('embedded' === $key && !$this->embedded_available()) {
            return 'no';
        }
        return parent::get_option($key, $empty_value);
    }

    /**
     * Si el embebido no está disponible, el interruptor "Modo de pago" se ve gris,
     * fijo en Redirección y con una advertencia.
     */
    public function get_form_fields()
    {
        $fields = parent::get_form_fields();
        if (isset($fields['embedded']) && !$this->embedded_available()) {
            // El valor por defecto NO se toca: WooCommerce lo usa para armar los ajustes
            // guardados la primera vez, y 'no' aquí dejaba el embebido apagado para siempre.
            // Lo que se ve bloqueado lo decide get_option('embedded').
            $fields['embedded']['custom_attributes']['disabled'] = 'disabled';
        }
        return $fields;
    }

    /**
     * Formulario único: lo muestra la pasarela anfitriona (transferencia normal).
     */
    function init_form_fields()
    {
        $this->form_fields = array(
            'enabled' => array(
                'title' => __('Habilitar/Deshabilitar', 'woocommerce-khipu-gateway'),
                'type' => 'checkbox',
                'label' => __('Habilita Khipu', 'woocommerce-khipu-gateway'),
                'description' => __('Activa o desactiva todos los medios de pago de Khipu en el checkout.', 'woocommerce-khipu-gateway'),
                'desc_tip' => true,
                'default' => 'yes'
            ),
            'receiver_id' => array(
                'title' => __('Id de cobrador', 'woocommerce-khipu-gateway'),
                'type' => 'text',
                'description' => __('Ingrese su Id de cobrador. Se obtiene en https://khipu.com/merchant/profile ', 'woocommerce-khipu-gateway'),
                'default' => '',
                'desc_tip' => true
            ),
            'secret' => array(
                'title' => __('Llave', 'woocommerce-khipu-gateway'),
                'type' => 'password',
                'custom_attributes' => array('autocomplete' => 'new-password'),
                'description' => __('Ingrese su llave secreta. Se obtiene en https://khipu.com/merchant/profile ', 'woocommerce-khipu-gateway'),
                'default' => '',
                'desc_tip' => true
            ),
            'api_key' => array(
                'title' => __('Api Key', 'woocommerce-khipu-gateway'),
                'type' => 'password',
                'custom_attributes' => array('autocomplete' => 'new-password'),
                'description' => __('Ingrese su Api Key. Se obtiene en https://khipu.com/merchant/profile ', 'woocommerce-khipu-gateway'),
                'default' => '',
                'desc_tip' => true
            ),
            'title' => array(
                'title' => __('Título', 'woocommerce-khipu-gateway'),
                'type' => 'text',
                'description' => __('Título que ve el comprador. Cada medio de pago se muestra como "Título - Medio".', 'woocommerce-khipu-gateway'),
                'default' => 'Khipu',
                'desc_tip' => true
            ),
            'description' => array(
                'title' => __('Descripción', 'woocommerce-khipu-gateway'),
                'type' => 'textarea',
                'description' => __('Descripción que ve el comprador al elegir un medio de Khipu.', 'woocommerce-khipu-gateway'),
                'desc_tip' => true,
                'default' => 'Paga con tu banco'
            ),
            'embedded' => array(
                'title' => __('Modo de pago', 'woocommerce-khipu-gateway'),
                'type' => 'checkbox',
                'label' => ' ',
                'class' => 'khipu-toggle',
                'custom_attributes' => array('aria-label' => 'Modo de pago: a la izquierda Embebido, a la derecha Redirección'),
                'description' => __('Embebido no funciona para «Transferencia normal»: ese medio de pago siempre va por redirección.', 'woocommerce-khipu-gateway'),
                'desc_tip' => __('Embebido abre Khipu dentro de la tienda. Redirección lleva al comprador al sitio de Khipu.', 'woocommerce-khipu-gateway'),
                'default' => 'yes'
            ),
            'enabled_methods' => array(
                'title' => __('Medios de pago a mostrar', 'woocommerce-khipu-gateway'),
                'type' => 'khipu_methods',
                'default' => ''
            ),
            'after_payment_status' => array(
                'title' => __('Estado del pedido pagado.', 'woocommerce-khipu-gateway'),
                'description' => __('Seleccione estado con el que desea dejar sus órdenes luego de pagadas.', 'woocommerce-khipu-gateway'),
                'type' => 'select',
                'options' => array(
                    'wc-processing' => __('Procesando', 'woocommerce-khipu-gateway'),
                    'wc-completed' => __('Completado', 'woocommerce-khipu-gateway'),
                ),
                'default' => 'wc-processing',
                'desc_tip' => true
            ),
        );
    }

    /**
     * Check if this gateway is enabled and available in the user's country
     */
    function is_valid_for_use()
    {
        return $this->is_configured()
            && $this->is_method_selected()
            && $this->is_payment_method_available()
            && $this->is_method_reviewed();
    }

    /** Medios que el comercio ya vio en el panel (ver WC_Khipu_Methods::is_reviewed()). */
    const REVIEWED_OPTION = 'woocommerce_khipu_reviewed_methods';

    /**
     * Registro de medios revisados de este cobrador. Si todavía no existe (tienda que
     * actualiza desde 4.3.1, credenciales recién guardadas o cambiadas) se crea con los
     * medios que la cuenta tiene ahora, en la primera lectura buena. Si Khipu no responde
     * no se crea ni se cambia nada.
     *
     * @return array|null
     */
    public function reviewed_record()
    {
        $record = get_option(self::REVIEWED_OPTION, null);
        if (WC_Khipu_Methods::has_review_record($record, $this->receiver_id)) {
            return $record;
        }
        if (!$this->is_configured()) {
            return null;
        }
        $ids = $this->account_method_ids();
        if (empty($ids)) {
            return null;
        }
        $record = WC_Khipu_Methods::review_snapshot($this->receiver_id, $ids);
        update_option(self::REVIEWED_OPTION, $record, false);
        return $record;
    }

    /**
     * El comercio ya vio este medio en el panel. Un medio que la cuenta ganó después no se
     * ofrece hasta que se guarde el panel con ese medio marcado.
     */
    function is_method_reviewed()
    {
        return WC_Khipu_Methods::is_reviewed(static::METHOD_ID, $this->reviewed_record(), $this->receiver_id);
    }

    function is_configured()
    {
        return $this->secret && $this->receiver_id && $this->api_key;
    }

    /**
     * El admin marcó este medio en el panel (sin selección guardada: todos).
     */
    function is_method_selected()
    {
        return WC_Khipu_Methods::is_selected(static::METHOD_ID, $this->get_option('enabled_methods'));
    }

    /**
     * La cuenta de cobro tiene este medio habilitado en Khipu.
     */
    function is_payment_method_available()
    {
        return self::methods_include_any(
            $this->get_payment_methods(),
            self::required_method_ids(get_woocommerce_currency(), static::METHOD_ID)
        );
    }

    /**
     * Process the payment and return the result: lleva a la página de pago del
     * pedido, donde receipt_page() crea el pago en Khipu. Sirve para el checkout
     * clásico y para Blocks. (Antes vivía en cada pasarela; ahora es compartido.)
     */
    function process_payment($order_id)
    {
        $order = new WC_Order($order_id);
        if (!$this->is_method_reviewed()) {
            // WooCommerce ya rechaza un medio no disponible; esto cubre una petición directa.
            wc_add_notice(__('Este medio de pago no está disponible. Elige otro medio de pago.', 'woocommerce-khipu-gateway'), 'error');
            return array('result' => 'failure');
        }
        if (WC_Khipu_Methods::out_of_range(static::METHOD_ID, $order->get_currency(), $order->get_total())) {
            // La fila ya se oculta fuera de su rango; esto cubre un total que cambió después de elegirla.
            wc_add_notice(WC_Khipu_Methods::range_message(static::METHOD_ID, $order->get_currency()), 'error');
            return array('result' => 'failure');
        }
        return array('result' => 'success', 'redirect' => $order->get_checkout_payment_url(true));
    }

    /**
     * Output for the order received page.
     */
    function receipt_page($order)
    {
        $this->render_receipt($order);
    }

    /**
     * Headers estándar para llamadas a la API de Khipu — compartido entre
     * este archivo y WC_Khipu_Refund_Service.
     *
     * @param string $api_key
     * @return array
     */
    public static function build_api_headers($api_key)
    {
        return [
            'x-api-key'    => $api_key,
            'Content-Type' => 'application/json',
            'User-Agent'   => 'khipu-api-php-client/' . self::API_VERSION . '|woocommerce-khipu/' . self::PLUGIN_VERSION,
        ];
    }

    function comm_error($exception = null)
    {
        if (!$exception) {
            $msg = __('Error de comunicación con khipu, por favor intente nuevamente más tarde.', 'woocommerce-khipu-gateway');
        } else {
            $msg = "<h2>Error de comunicación con khipu</h2><ul><li><strong>Código</strong>:" . $exception->getStatus() . "</li>";
            $msg .= "<li><strong>Mensaje</strong>: " . $exception->getMessage() . "</li>";
            if (method_exists($exception, 'getErrors')) {
                $msg .= "<li>Errores<ul>";
                foreach ($exception->getErrors() as $errorItem) {
                    $msg .= "<li><strong>" . $errorItem->getField() . "</strong>: " . $errorItem->getMessage() . "</li>";
                }
                $msg .= "</ul></li>";
            }
            $msg .= "</ul>";
        }
        return "<div class='woocommerce-error'>$msg</div>";
    }

    /**
     * Create the payment on khipu and try to start the app.
     */
    function create_payment($order_id)
    {
        $order = new WC_Order($order_id);
        $item_names = array();

        if (sizeof($order->get_items()) > 0) {
            foreach ($order->get_items() as $item) {
                if ($item['qty']) {
                    $item_names[] = $item['qty'] . ' x ' . $item['name'];
                }
            }
        }

        $headers = self::build_api_headers($this->api_key);
        $payments_url = 'https://payment-api.khipu.com/v3/payments';
        $cartProductsKhipu = '';
        foreach ($item_names as $product) {
            $cartProductsKhipu .= "\n\r" . $product;
        }

        $data = [
            'subject'           => 'Orden ' . $order->get_order_number() . ' - ' . get_bloginfo('name'),
            'currency'          => $order->get_currency(),
            'amount'            => (float) number_format($order->get_total(), absint(get_option('woocommerce_price_num_decimals', 2)), '.', ''),
            'transaction_id'    => ltrim($order->get_order_number(), '#'),
            'custom'            => serialize([$order_id, $order->get_order_key()]),
            'body'              => WC_Khipu_Methods::fit_text('Productos incluidos en la compra:' . $cartProductsKhipu, self::PAYMENT_BODY_MAX_CHARS),
            'return_url'        => $this->get_return_url($order),
            'cancel_url'        => $order->get_checkout_payment_url(),
            'notify_url'        => $this->notify_url,
            'notify_api_version'=> '3.0',
            'payer_email'       => $order->get_billing_email(),
        ];
        // El medio de la fila que eligió el comprador (uno solo: la API no acepta
        // combinaciones). Khipu muestra solo ese medio, en Khipu Web y en redirección.
        // Qué filas lo mandan se decide en WC_Khipu_Methods::mandatory_method().
        $mandatory = WC_Khipu_Methods::mandatory_method(static::METHOD_ID);
        if (null !== $mandatory) {
            $data['mandatory_payment_method'] = $mandatory;
        }

        $held_duration = get_option('woocommerce_hold_stock_minutes');

        if ($held_duration > 1 && 'yes' == get_option('woocommerce_manage_stock')) {
            $interval = new DateInterval('PT' . $held_duration . 'M');
            $timeout = new DateTime('now');
            $timeout->add($interval);
            $data['expires_date'] = $timeout->format(DateTime::ATOM);
        }

        $response = wp_remote_post($payments_url, [
            'headers' => $headers,
            'body'    => json_encode($data),
            'method'  => 'POST'
        ]);

        if (is_wp_error($response)) {
            // comm_error() espera una excepción (getStatus), no un string: se loguea el detalle.
            if (function_exists('wc_get_logger')) {
                wc_get_logger()->error(sprintf('Khipu create payment: %s', $response->get_error_message()), array('source' => 'khipu'));
            }
            return $this->comm_error();
        }

        if ($this->confirm_api_key_rejection($response, '/v3/payments')) {
            // Khipu ya no se ofrece en el checkout; este comprador elige otro medio.
            return "<div class='woocommerce-error'>" . esc_html__('Khipu no está disponible en este momento. Elige otro medio de pago.', 'woocommerce-khipu-gateway') . "</div>";
        }

        $response_body = wp_remote_retrieve_body($response);
        $createPaymentResponse = json_decode($response_body);

        $http_code = (int) wp_remote_retrieve_response_code($response);
        if (empty($createPaymentResponse) || $http_code >= 400 || isset($createPaymentResponse->error) || isset($createPaymentResponse->errors) || empty($createPaymentResponse->payment_id)) {
            // Khipu responde 4xx con {status, message, errors:[{field, message}]}: se registra para el comercio.
            if (function_exists('wc_get_logger')) {
                wc_get_logger()->error(sprintf('Khipu create payment: HTTP %d %s', $http_code, is_string($response_body) ? substr($response_body, 0, 1000) : ''), array('source' => 'khipu'));
            }
            $error_message = json_encode(isset($createPaymentResponse->errors) ? $createPaymentResponse->errors : (isset($createPaymentResponse->error) ? $createPaymentResponse->error : $response_body));
            return "<div class='woocommerce-error'>Error ab: No se pudo crear el pago. " . esc_html($error_message) . "</div>";
        }

        return $createPaymentResponse;
    }

    private function get_payment_response($payment_id)
    {
        $headers = self::build_api_headers($this->api_key);

        $payments_url = 'https://payment-api.khipu.com/v3/payments/' . $payment_id;

        $response = wp_remote_get($payments_url, [
            'headers' => $headers
        ]);

        if (is_wp_error($response)) {
            return null;
        }

        return json_decode(wp_remote_retrieve_body($response));
    }

    /**
     * Check for Khipu IPN Response
     */
    function check_ipn_response()
    {
        @ob_clean();
        WC_Khipu_Credentials::send_status(401);

        // Sin llave secreta configurada la firma se podría calcular con llave vacía.
        if ('' === (string) $this->secret) {
            WC_Khipu_Credentials::send_status(401);
            exit('Not configured');
        }

        // La cabecera se comprueba antes de leer el cuerpo: sin ella no hay nada que firmar.
        $signature = isset($_SERVER['HTTP_X_KHIPU_SIGNATURE']) ? (string) $_SERVER['HTTP_X_KHIPU_SIGNATURE'] : '';
        if ('' === $signature) {
            WC_Khipu_Credentials::send_status(401);
            exit("Missing signature");
        }
        // Un cuerpo grande no es de Khipu: no se lee entero ni se firma.
        $content_length = isset($_SERVER['CONTENT_LENGTH']) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
        if ($content_length > self::NOTIFICATION_MAX_BYTES) {
            WC_Khipu_Credentials::send_status(413);
            exit('Payload too large');
        }
        $raw_post = (string) file_get_contents('php://input', false, null, 0, self::NOTIFICATION_MAX_BYTES + 1);
        if (strlen($raw_post) > self::NOTIFICATION_MAX_BYTES) {
            WC_Khipu_Credentials::send_status(413);
            exit('Payload too large');
        }

        $t_value = '';
        $s_value = '';
        foreach (explode(',', $signature, 2) as $part) {
            if (false === strpos($part, '=')) {
                continue;
            }
            list($key, $value) = explode('=', $part, 2);
            if ('t' === $key) {
                $t_value = $value;
            } elseif ('s' === $key) {
                $s_value = $value;
            }
        }
        $hmac_base64 = base64_encode(hash_hmac('sha256', $t_value . '.' . $raw_post, $this->secret, true));

        if ('' === $s_value || !hash_equals($hmac_base64, $s_value)) {
            // Solo una notificación con forma de Khipu cuenta para el aviso de la Llave.
            if (WC_Khipu_Credentials::is_well_formed_signature($t_value, $s_value)) {
                WC_Khipu_Credentials::record_signature_mismatch();
            }
            WC_Khipu_Credentials::send_status(401);
            exit("Invalid signature");
        }
        WC_Khipu_Credentials::record_signature_match();

        $paymentResponse = json_decode($raw_post);
        if (!$paymentResponse) {
            WC_Khipu_Credentials::send_status(401);
            exit("No payment response for payment ID");
        }

        $order = $this->get_order($paymentResponse);
        if (false === $order) {
            WC_Khipu_Credentials::send_status(401);
            exit("No order for payment response");
        }
        if (!$order) {
            // Un pedido que no existe (borrado, o aviso de otra tienda) tampoco existirá en
            // el reintento: se responde 200 para que Khipu no insista, y queda en el log.
            if (function_exists('wc_get_logger')) {
                wc_get_logger()->warning(sprintf('Khipu webhook: no order for notification (payment_id %s)', isset($paymentResponse->payment_id) && is_scalar($paymentResponse->payment_id) ? sanitize_text_field((string) $paymentResponse->payment_id) : '?'), array('source' => 'khipu'));
            }
            WC_Khipu_Credentials::send_status(200);
            exit("No order for payment response");
        }

        if (!in_array($order->get_payment_method(), self::GATEWAY_IDS, true)) {
            WC_Khipu_Credentials::send_status(401);
            exit('Order is not a Khipu order');
        }

        $expected = self::expected_amount($order);
        $posted_amount = isset($paymentResponse->amount) ? $paymentResponse->amount : null;
        if (!self::amount_matches($posted_amount, $order)) {
            WC_Khipu_Credentials::send_status(401);
            exit('Wrong amount. Expected: ' . esc_html((string) $expected) . ' got ' . esc_html(is_scalar($posted_amount) ? (string) $posted_amount : gettype($posted_amount)));
        }

        // Un pedido a la vez: dos avisos simultáneos (Khipu reintenta) no deben completar el
        // pago dos veces. El candado vive en MySQL y se suelta al terminar la petición.
        $payment_id = isset($paymentResponse->payment_id) && is_scalar($paymentResponse->payment_id) ? (string) $paymentResponse->payment_id : '';
        // Un cobro distinto del guardado se consulta a Khipu antes de tomar el candado, para no
        // hacer esperar a la cancelación del modal ni a otro aviso mientras Khipu responde.
        $other_check = null;
        if ('' === $payment_id || $payment_id !== (string) $order->get_meta(self::META_PAYMENT_ID)) {
            $other_check = $this->check_other_payment($order, $payment_id);
        }
        global $wpdb;
        $lock_name = 'khipu_order_' . $order->get_id();
        $locked = '1' === (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock_name));
        if (!$locked) {
            WC_Khipu_Credentials::send_status(503);
            exit('Order busy, retry later');
        }
        $order = $this->reload_order($order->get_id());
        if (!$order) {
            $this->release_order_lock($lock_name);
            WC_Khipu_Credentials::send_status(200);
            exit("No order for payment response");
        }
        $currency = isset($paymentResponse->currency) && is_string($paymentResponse->currency) ? $paymentResponse->currency : '';
        list($code, $message, $stale_id) = $this->apply_notification($order, $payment_id, $other_check, $currency);
        $this->release_order_lock($lock_name);
        // El último cobro creado quedó sin usar (se pagó con uno anterior): se borra en segundo
        // plano, para no hacer esperar a Khipu (sin Action Scheduler, en el momento).
        if ('' !== $stale_id) {
            self::schedule_stale_discard($order->get_id(), $stale_id, $payment_id);
        }
        WC_Khipu_Credentials::send_status($code);
        exit($message);
    }

    /**
     * Aplica un aviso de pago (firma y monto ya verificados) a un pedido releído bajo el candado.
     *
     * @param WC_Order    $order
     * @param string      $payment_id  cobro del aviso
     * @param array|null  $other_check resultado de check_other_payment() si se consultó antes del candado
     * @param string      $currency    moneda del aviso (para la nota de un pedido cancelado)
     * @return array{0:int,1:string,2:string} [código HTTP, respuesta, cobro guardado que quedó sin usar o '']
     */
    public function apply_notification($order, $payment_id, $other_check = null, $currency = '')
    {
        // Idempotencia por código de pago: un aviso ya aplicado (aunque el comercio haya
        // cancelado o reembolsado el pedido después) no se vuelve a aplicar.
        if ('' !== $payment_id && (string) $order->get_transaction_id() === $payment_id) {
            return array(200, 'Notification already processed', '');
        }
        if ($order->has_status(array('completed', 'processing'))) {
            return $this->note_paid_twice($order, $payment_id, $other_check);
        }
        // Un pedido cancelado no se completa con un pago tardío (ver más abajo): solo pending,
        // on-hold y failed se marcan pagados.
        if (!$order->has_status(array('pending', 'on-hold', 'failed', 'cancelled'))) {
            // Reembolsado, borrador, etc.: un aviso tardío o repetido no revive el pedido.
            $order->add_order_note(sprintf(
                /* translators: 1: código de pago de Khipu, 2: estado del pedido */
                __('Khipu: se recibió un aviso de pago (código %1$s) pero el pedido está en «%2$s»; no se modificó.', 'woocommerce-khipu-gateway'),
                $payment_id,
                wc_get_order_status_name($order->get_status())
            ));
            if (function_exists('wc_get_logger')) {
                wc_get_logger()->warning(sprintf('Khipu webhook: order %d is %s, notification ignored (payment_id %s)', $order->get_id(), $order->get_status(), $payment_id), array('source' => 'khipu'));
            }
            return array(200, 'Notification ignored: order is ' . esc_html($order->get_status()), '');
        }
        // El aviso es de un cobro distinto del guardado en el pedido (p. ej. uno anterior que no
        // se pudo borrar al cambiar de medio y que el comprador pagó igual): antes de marcar nada
        // se le pregunta a Khipu por ese cobro.
        $stored_id = (string) $order->get_meta(self::META_PAYMENT_ID);
        $other = '' === $payment_id || $payment_id !== $stored_id;
        if ($other) {
            // Normalmente ya se consultó antes del candado; si el cobro guardado cambió entre
            // medio, se consulta ahora.
            list($decision, $reason) = null !== $other_check ? $other_check : $this->check_other_payment($order, $payment_id);
            if ('accept' !== $decision) {
                if (function_exists('wc_get_logger')) {
                    wc_get_logger()->warning(sprintf('Khipu webhook: order %d, payment %s is not the stored payment (%s) and was not accepted: %s', $order->get_id(), '' === $payment_id ? '?' : sanitize_text_field($payment_id), '' === $stored_id ? 'none' : $stored_id, $reason), array('source' => 'khipu'));
                }
                // 'retry': no se pudo saber, Khipu reintenta el aviso.
                return 'retry' === $decision ? array(503, 'Payment could not be verified, retry later', '') : array(400, 'Payment does not match order', '');
            }
        }
        // Pedido cancelado con un pago confirmado: no se registra el pago, no cambia de estado,
        // no se toca el stock ni salen correos al comprador (solo uno al comercio). El comercio decide.
        // Se responde 200 para que Khipu no reintente; un aviso repetido no suma otra nota.
        if ($order->has_status('cancelled')) {
            $noted = $order->get_meta(self::META_PAID_WHILE_CANCELLED);
            $noted = is_array($noted) ? $noted : array();
            if (in_array($payment_id, $noted, true)) {
                return array(200, 'Notification already noted: order is cancelled', '');
            }
            $noted[] = $payment_id;
            $order->update_meta_data(self::META_PAID_WHILE_CANCELLED, $noted);
            $order->save();
            $decimals = absint(get_option('woocommerce_price_num_decimals', 2));
            $amount = number_format(self::expected_amount($order), $decimals, '.', '');
            $currency = '' !== $currency ? strtoupper(sanitize_text_field($currency)) : $order->get_currency();
            $note = sprintf(
                /* translators: 1: código del cobro de Khipu, 2: monto, 3: moneda */
                __('Khipu informó que el cobro %1$s se pagó (%2$s %3$s), pero este pedido ya estaba cancelado. No se registró el pago, no cambió de estado y el stock no se tocó. Revisa el caso: entrega lo pagado con un pedido nuevo o devuelve el dinero al comprador.', 'woocommerce-khipu-gateway'),
                $payment_id,
                $amount,
                $currency
            );
            $order->add_order_note($note);
            self::mail_paid_while_cancelled($order, $payment_id, $amount, $currency, $note);
            if (function_exists('wc_get_logger')) {
                wc_get_logger()->warning(sprintf('Khipu webhook: order %d is cancelled; payment %s was paid and was not applied', $order->get_id(), $payment_id), array('source' => 'khipu'));
            }
            return array(200, 'Notification noted: order is cancelled', '');
        }
        if ($other) {
            $order->add_order_note('' === $stored_id
                /* translators: %s: código del cobro de Khipu con que se pagó */
                ? sprintf(__('Khipu: el pedido se pagó con un cobro anterior (%s).', 'woocommerce-khipu-gateway'), $payment_id)
                /* translators: 1: código del cobro con que se pagó, 2: código del último cobro creado para el pedido */
                : sprintf(__('Khipu: el pedido se pagó con un cobro anterior (%1$s), no con el último que se creó (%2$s).', 'woocommerce-khipu-gateway'), $payment_id, $stored_id));
        }
        /* translators: string contains placeholders. */
        $order->add_order_note(sprintf(__('Pago verificado con código único de verificación khipu %s', 'woocommerce-khipu-gateway'), $payment_id));
        $order->payment_complete($payment_id);
        $defined_status = $this->get_option('after_payment_status');
        if ($defined_status) {
            $order->update_status($defined_status);
        }
        return array(200, 'Notification processed', $other ? $stored_id : '');
    }

    /**
     * Borra un cobro que ya no debe pagarse, con la regla de siempre: primero GET; solo se
     * borra si sigue 'pending' y vigente. Pagado o en verificación no se toca, desconocido no
     * se toca, y ya borrado, vencido o 400 (no existe u otra cuenta) no necesita nada.
     *
     * @return array{0:string,1:string} [resultado, detalle]. Resultado: 'deleted';
     *         'delete_failed' (detalle: código HTTP del DELETE); 'paid' (detalle: estado);
     *         'unknown' (detalle: motivo); 'none' (nada que borrar).
     */
    public function delete_if_pending($payment_id)
    {
        $response = wp_remote_get('https://payment-api.khipu.com/v3/payments/' . rawurlencode($payment_id), array(
            'headers' => self::build_api_headers($this->api_key),
            'timeout' => 20,
        ));
        $code = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
        if (400 === $code) {
            return array('none', '');
        }
        $payment = $code >= 200 && $code < 300 ? json_decode(wp_remote_retrieve_body($response)) : null;
        $status = is_object($payment) && isset($payment->status) && is_string($payment->status) ? $payment->status : '';
        if ('pending' === $status && !empty($payment->expires_date)) {
            $expires = strtotime((string) $payment->expires_date);
            if (false !== $expires && $expires <= time()) {
                return array('none', ''); // Vencido: ya no se puede pagar.
            }
        }
        if (in_array($status, array('deleted', 'expired'), true)) {
            return array('none', '');
        }
        if (in_array($status, array('verifying', 'done'), true)) {
            return array('paid', $status);
        }
        if ('pending' !== $status) {
            return array('unknown', 0 === $code ? 'sin respuesta' : ('' !== $status ? 'estado «' . sanitize_text_field($status) . '»' : 'HTTP ' . $code));
        }
        $deleted = $this->delete_payment($payment_id);
        return $deleted >= 200 && $deleted < 300 ? array('deleted', '') : array('delete_failed', (string) $deleted);
    }

    const STALE_PAYMENT_ACTION = 'khipu_discard_stale_payment';

    /** Encola discard_stale_payment() (Action Scheduler) o, si no hay, la corre en el momento. */
    public static function schedule_stale_discard($order_id, $stale_id, $paid_with)
    {
        $args = array((int) $order_id, (string) $stale_id, (string) $paid_with);
        try {
            if (function_exists('as_enqueue_async_action')) {
                if (!function_exists('as_has_scheduled_action') || !as_has_scheduled_action(self::STALE_PAYMENT_ACTION, $args, 'khipu')) {
                    as_enqueue_async_action(self::STALE_PAYMENT_ACTION, $args, 'khipu');
                }
                return;
            }
            self::run_stale_discard($order_id, $stale_id, $paid_with);
        } catch (\Throwable $e) {
            if (function_exists('wc_get_logger')) {
                wc_get_logger()->error(sprintf('Khipu: error al programar el borrado del cobro sin usar %s del pedido %d: %s', $stale_id, (int) $order_id, $e->getMessage()), array('source' => 'khipu'));
            }
        }
    }

    /** Acción en segundo plano (STALE_PAYMENT_ACTION). */
    public static function run_stale_discard($order_id, $stale_id, $paid_with)
    {
        try {
            $order = wc_get_order($order_id);
            if (!($order instanceof WC_Order)) {
                return;
            }
            $gateways = WC()->payment_gateways()->payment_gateways();
            $gateway  = isset($gateways[$order->get_payment_method()]) ? $gateways[$order->get_payment_method()] : null;
            if ($gateway instanceof WC_Gateway_khipu_abstract) {
                $gateway->discard_stale_payment($order, (string) $stale_id, (string) $paid_with);
            }
        } catch (\Throwable $e) {
            if (function_exists('wc_get_logger')) {
                wc_get_logger()->error(sprintf('Khipu: error al borrar el cobro sin usar %s del pedido %d: %s', $stale_id, (int) $order_id, $e->getMessage()), array('source' => 'khipu'));
            }
        }
    }

    /**
     * El pedido se pagó con un cobro anterior: el último cobro creado ($stale_id) no debe
     * quedar pagable (ver delete_if_pending()). Cada resultado que el comercio deba saber
     * deja una nota.
     */
    public function discard_stale_payment($order, $stale_id, $paid_with)
    {
        list($result, $detail) = $this->delete_if_pending($stale_id);
        if ('deleted' === $result) {
            /* translators: 1: último cobro creado, 2: cobro con que se pagó */
            $order->add_order_note(sprintf(__('Khipu: se eliminó el cobro %1$s, que quedó sin usar porque el pedido se pagó con el cobro anterior %2$s.', 'woocommerce-khipu-gateway'), $stale_id, $paid_with));
        } elseif ('delete_failed' === $result) {
            /* translators: 1: último cobro creado, 2: código HTTP, 3: cobro con que se pagó */
            $order->add_order_note(sprintf(__('Khipu: no se pudo eliminar el cobro %1$s (HTTP %2$d), que quedó sin usar porque el pedido se pagó con el cobro anterior %3$s. Revisa en Khipu que no se pague.', 'woocommerce-khipu-gateway'), $stale_id, (int) $detail, $paid_with));
        } elseif ('paid' === $result) {
            /* translators: 1: último cobro creado, 2: estado en Khipu, 3: cobro con que se pagó */
            $order->add_order_note(sprintf(__('Khipu: el cobro %1$s de este pedido también está «%2$s» en Khipu, y el pedido ya se pagó con el cobro anterior %3$s. No se tocó. Revisa el caso: puede ser un pago doble.', 'woocommerce-khipu-gateway'), $stale_id, $detail, $paid_with));
        } elseif ('unknown' === $result) {
            /* translators: 1: último cobro creado, 2: motivo, 3: cobro con que se pagó */
            $order->add_order_note(sprintf(__('Khipu: no se pudo consultar el cobro %1$s (%2$s), que quedó sin usar porque el pedido se pagó con el cobro anterior %3$s; no se eliminó. Revisa en Khipu que no se pague.', 'woocommerce-khipu-gateway'), $stale_id, $detail, $paid_with));
        }
    }

    const CANCELLED_PAYMENT_ACTION = 'khipu_delete_cancelled_payment';

    /**
     * Gancho woocommerce_order_status_cancelled: un pedido de Khipu que se cancela (por
     * vencimiento de la retención de stock o a mano) no debe dejar su cobro pagable. Aquí solo
     * se encola el borrado (Action Scheduler) para no hacer esperar la cancelación a Khipu: la
     * cancelación nunca se bloquea ni se corta por esto. La cancelación desde el modal ya
     * borró el cobro y quitó su registro del pedido: no se encola nada.
     *
     * @param int           $order_id
     * @param WC_Order|null $order
     */
    public static function on_order_cancelled($order_id, $order = null)
    {
        try {
            if (!($order instanceof WC_Order)) {
                $order = wc_get_order($order_id);
            }
            if (!($order instanceof WC_Order) || !in_array($order->get_payment_method(), self::GATEWAY_IDS, true)
                || '' === (string) $order->get_meta(self::META_PAYMENT_ID)) {
                return;
            }
            // Un pedido ya pagado que el comercio cancela a mano: su cobro está pagado, no hay
            // nada que borrar ni que avisar.
            if ($order->get_date_paid() || '' !== (string) $order->get_transaction_id()) {
                return;
            }
            $args = array((int) $order->get_id());
            if (function_exists('as_enqueue_async_action')) {
                if (!function_exists('as_has_scheduled_action') || !as_has_scheduled_action(self::CANCELLED_PAYMENT_ACTION, $args, 'khipu')) {
                    as_enqueue_async_action(self::CANCELLED_PAYMENT_ACTION, $args, 'khipu');
                }
                return;
            }
            self::delete_cancelled_payment($order->get_id());
        } catch (\Throwable $e) {
            if (function_exists('wc_get_logger')) {
                wc_get_logger()->error(sprintf('Khipu: error al preparar el borrado del cobro del pedido cancelado %d: %s', (int) $order_id, $e->getMessage()), array('source' => 'khipu'));
            }
        }
    }

    /**
     * Acción en segundo plano (CANCELLED_PAYMENT_ACTION): borra el cobro guardado de un pedido
     * cancelado con delete_if_pending(). Si el pedido ya no está cancelado (se reabrió) o ya no
     * tiene cobro guardado, no hace nada. Deja nota cuando no se pudo borrar.
     *
     * @param int $order_id
     */
    public static function delete_cancelled_payment($order_id)
    {
        try {
            $order = wc_get_order($order_id);
            if (!($order instanceof WC_Order) || !$order->has_status('cancelled') || !in_array($order->get_payment_method(), self::GATEWAY_IDS, true)) {
                return;
            }
            $pid = (string) $order->get_meta(self::META_PAYMENT_ID);
            if ('' === $pid) {
                return;
            }
            $gateways = WC()->payment_gateways()->payment_gateways();
            $gateway  = isset($gateways[$order->get_payment_method()]) ? $gateways[$order->get_payment_method()] : null;
            if (!($gateway instanceof WC_Gateway_khipu_abstract)) {
                return;
            }
            // Cobro de otra cuenta de cobro (la tienda cambió de cuenta): no se puede borrar.
            $receiver = (string) $order->get_meta(self::META_PAYMENT_RECEIVER);
            if ('' !== $receiver && $receiver !== (string) $gateway->receiver_id) {
                return;
            }
            list($result, $detail) = $gateway->delete_if_pending($pid);
            if ('deleted' === $result) {
                /* translators: %s: código del cobro de Khipu */
                $order->add_order_note(sprintf(__('Khipu: se eliminó el cobro %s porque el pedido se canceló.', 'woocommerce-khipu-gateway'), $pid));
            } elseif ('delete_failed' === $result) {
                /* translators: 1: código del cobro, 2: código HTTP */
                $order->add_order_note(sprintf(__('Khipu: el pedido se canceló, pero no se pudo eliminar su cobro %1$s (HTTP %2$d). Revisa en Khipu que no se pague: si se paga, el pedido sigue cancelado y queda una nota.', 'woocommerce-khipu-gateway'), $pid, (int) $detail));
            } elseif ('paid' === $result && 'done' === $detail) {
                /* translators: %s: código del cobro */
                $order->add_order_note(sprintf(__('Khipu: el pedido se canceló, pero su cobro %s ya está pagado en Khipu. No se tocó. Revisa el caso: el comprador pagó.', 'woocommerce-khipu-gateway'), $pid));
            } elseif ('paid' === $result) {
                /* translators: %s: código del cobro */
                $order->add_order_note(sprintf(__('Khipu: el pedido se canceló, pero su cobro %s está en verificación en Khipu. No se tocó. Revisa el caso: el comprador puede haber pagado.', 'woocommerce-khipu-gateway'), $pid));
            } elseif ('unknown' === $result) {
                /* translators: 1: código del cobro, 2: motivo */
                $order->add_order_note(sprintf(__('Khipu: el pedido se canceló, pero no se pudo consultar su cobro %1$s (%2$s); no se eliminó. Revisa en Khipu que no se pague: si se paga, el pedido sigue cancelado y queda una nota.', 'woocommerce-khipu-gateway'), $pid, $detail));
            }
        } catch (\Throwable $e) {
            if (function_exists('wc_get_logger')) {
                wc_get_logger()->error(sprintf('Khipu: error al borrar el cobro del pedido cancelado %d: %s', (int) $order_id, $e->getMessage()), array('source' => 'khipu'));
            }
        }
    }

    /**
     * Las versiones anteriores a 4.3.0 guardaban una configuración por pasarela, con la llave
     * y la API key en texto plano, que el plugin ya no usa. Se borran solo cuando el panel
     * único tiene credenciales completas: antes, el aviso de actualización las necesita para
     * saber que la tienda viene de una versión anterior.
     *
     * @return bool true si el panel tiene credenciales completas (y las opciones viejas ya no existen)
     */
    public static function delete_legacy_settings()
    {
        $settings = get_option(self::SETTINGS_OPTION, array());
        if (!is_array($settings)) {
            return false;
        }
        foreach (array('receiver_id', 'secret', 'api_key') as $field) {
            if (empty($settings[$field])) {
                return false;
            }
        }
        foreach (self::LEGACY_SETTINGS_OPTIONS as $option) {
            delete_option($option);
        }
        return true;
    }

    /** admin_init: una sola vez por tienda, cuando ya hay credenciales completas. */
    public static function maybe_delete_legacy_settings()
    {
        if ('yes' === get_option(self::LEGACY_CLEANED_OPTION)) {
            return;
        }
        if (self::delete_legacy_settings()) {
            update_option(self::LEGACY_CLEANED_OPTION, 'yes');
        }
    }

    /**
     * Aviso por correo al comercio de un pago que llegó con el pedido ya cancelado (una vez por
     * cobro: lo llama apply_notification() después de guardar la marca anti-duplicado). Va al
     * destinatario del correo «Nuevo pedido» de WooCommerce o, si no hay, al administrador.
     * Sin datos del comprador. Un fallo no cambia nada más: queda en el log.
     */
    private static function mail_paid_while_cancelled($order, $payment_id, $amount, $currency, $note)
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
            if ('' === $to || !function_exists('wc_mail')) {
                return;
            }
            /* translators: %s: número del pedido */
            $subject = sprintf(__('Khipu: el pedido #%s estaba cancelado y recibió un pago', 'woocommerce-khipu-gateway'), $order->get_order_number());
            $body = implode("\n", array(
                /* translators: %s: número del pedido */
                sprintf(__('Pedido: #%s', 'woocommerce-khipu-gateway'), $order->get_order_number()),
                /* translators: %s: código del cobro de Khipu */
                sprintf(__('Cobro de Khipu: %s', 'woocommerce-khipu-gateway'), $payment_id),
                /* translators: 1: monto, 2: moneda */
                sprintf(__('Monto: %1$s %2$s', 'woocommerce-khipu-gateway'), $amount, $currency),
                '',
                $note,
                '',
                function_exists('admin_url') ? admin_url('admin.php?page=wc-orders&action=edit&id=' . (int) $order->get_id()) : '',
            ));
            // wc_mail() envía con el tipo de correo de WooCommerce (HTML por defecto, que pisa la
            // cabecera): el texto va escapado y con los saltos de línea como <br>.
            if (!wc_mail($to, $subject, nl2br(esc_html($body)))) {
                throw new \RuntimeException('wc_mail devolvió false');
            }
        } catch (\Throwable $e) {
            if (function_exists('wc_get_logger')) {
                wc_get_logger()->warning(sprintf('Khipu: no se pudo enviar el correo del pago al pedido cancelado %d: %s', $order->get_id(), $e->getMessage()), array('source' => 'khipu'));
            }
        }
    }

    /**
     * Pedido ya pagado (processing/completed) y aviso de otro cobro pagado: no se toca el pedido,
     * pero se deja una nota para el comercio (una sola vez por cobro) por si el comprador pagó
     * dos veces. Un cobro distinto del guardado se confirma con Khipu antes de anotarlo.
     *
     * @return array{0:int,1:string,2:string}
     */
    private function note_paid_twice($order, $payment_id, $other_check)
    {
        if ('' === $payment_id) {
            return array(200, 'Notification already processed', '');
        }
        $noted = $order->get_meta(self::META_PAID_TWICE);
        $noted = is_array($noted) ? $noted : array();
        if (in_array($payment_id, $noted, true)) {
            return array(200, 'Notification already processed', '');
        }
        if ($payment_id !== (string) $order->get_meta(self::META_PAYMENT_ID)) {
            list($decision, $reason) = null !== $other_check ? $other_check : $this->check_other_payment($order, $payment_id);
            if ('accept' !== $decision) {
                if (function_exists('wc_get_logger')) {
                    wc_get_logger()->warning(sprintf('Khipu webhook: order %d is already paid; payment %s was not confirmed: %s', $order->get_id(), sanitize_text_field($payment_id), $reason), array('source' => 'khipu'));
                }
                return 'retry' === $decision ? array(503, 'Payment could not be verified, retry later', '') : array(200, 'Notification already processed', '');
            }
        }
        $noted[] = $payment_id;
        $order->update_meta_data(self::META_PAID_TWICE, $noted);
        $order->save();
        $amount = number_format(self::expected_amount($order), absint(get_option('woocommerce_price_num_decimals', 2)), '.', '');
        $paid_with = (string) $order->get_transaction_id();
        if ('' === $paid_with && $payment_id === (string) $order->get_meta(self::META_PAYMENT_ID)) {
            // Pedido marcado como pagado a mano antes del aviso: es el mismo cobro, no un pago doble.
            $order->add_order_note(sprintf(
                /* translators: 1: cobro de Khipu, 2: monto, 3: moneda */
                __('Khipu confirmó el pago del cobro %1$s por %2$s %3$s. El pedido ya estaba marcado como pagado y no se modificó.', 'woocommerce-khipu-gateway'),
                $payment_id,
                $amount,
                $order->get_currency()
            ));
            return array(200, 'Notification already processed', '');
        }
        $order->add_order_note('' !== $paid_with
            /* translators: 1: cobro con que se pagó el pedido, 2: otro cobro pagado, 3: monto, 4: moneda */
            ? sprintf(__('Khipu: el pedido ya estaba pagado con el cobro %1$s y Khipu informó otro pago, el cobro %2$s por %3$s %4$s. Revisa si el comprador pagó dos veces y, si es así, devuelve uno de los pagos.', 'woocommerce-khipu-gateway'), $paid_with, $payment_id, $amount, $order->get_currency())
            /* translators: 1: otro cobro pagado, 2: monto, 3: moneda */
            : sprintf(__('Khipu: el pedido ya estaba pagado y Khipu informó otro pago, el cobro %1$s por %2$s %3$s. Revisa si el comprador pagó dos veces y, si es así, devuelve uno de los pagos.', 'woocommerce-khipu-gateway'), $payment_id, $amount, $order->get_currency()));
        if (function_exists('wc_get_logger')) {
            wc_get_logger()->warning(sprintf('Khipu webhook: order %d was already paid (%s); payment %s was also paid', $order->get_id(), '' === $paid_with ? '?' : $paid_with, $payment_id), array('source' => 'khipu'));
        }
        return array(200, 'Notification noted: order was already paid', '');
    }

    /** Total del pedido redondeado a los decimales de la tienda, como se le cobró a Khipu. */
    private static function expected_amount($order)
    {
        return (float) number_format($order->get_total(), absint(get_option('woocommerce_price_num_decimals', 2)), '.', '');
    }

    /** @param mixed $amount monto que trae Khipu */
    private static function amount_matches($amount, $order)
    {
        return is_numeric($amount) && abs((float) $amount - self::expected_amount($order)) <= 0.00001;
    }

    /**
     * Cobro de un aviso de pago que no es el guardado en el pedido: se acepta solo si Khipu,
     * consultado con las credenciales de la tienda, responde 2xx (es de esta cuenta de cobro),
     * el cobro está 'done', su transaction_id es este pedido y monto y moneda coinciden.
     *
     * @return array{0:string,1:string} [decisión, motivo]. Decisión: 'accept'; 'reject' (Khipu
     *         respondió y el cobro no cumple, o respondió 400: no existe o es de otra cuenta);
     *         'retry' (no se pudo saber: red caída, 403, 404, 429, 5xx o respuesta rara; o el
     *         cobro sigue 'pending' o 'verifying').
     */
    public function check_other_payment($order, $payment_id)
    {
        if ('' === (string) $payment_id) {
            return array('reject', 'notification without payment_id');
        }
        $response = wp_remote_get('https://payment-api.khipu.com/v3/payments/' . rawurlencode($payment_id), array(
            'headers' => self::build_api_headers($this->api_key),
            'timeout' => 20,
        ));
        if (is_wp_error($response)) {
            return array('retry', 'no response from Khipu');
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        if (400 === $code) {
            return array('reject', 'HTTP 400 (payment does not exist or belongs to another account)');
        }
        if ($code < 200 || $code >= 300) {
            return array('retry', 'HTTP ' . $code);
        }
        $payment = json_decode(wp_remote_retrieve_body($response));
        if (!is_object($payment) || !isset($payment->status) || !is_string($payment->status)) {
            return array('retry', 'unexpected response');
        }
        if (in_array($payment->status, array('pending', 'verifying'), true)) {
            // Aún no está pagado en Khipu (o la consulta va atrasada respecto del aviso): se reintenta.
            return array('retry', 'status ' . $payment->status);
        }
        if ('done' !== $payment->status) {
            return array('reject', 'status ' . sanitize_text_field($payment->status));
        }
        $transaction_id = isset($payment->transaction_id) && is_scalar($payment->transaction_id) ? (string) $payment->transaction_id : '';
        if ($transaction_id !== ltrim((string) $order->get_order_number(), '#')) {
            return array('reject', 'transaction_id ' . sanitize_text_field($transaction_id) . ' is another order');
        }
        if (!self::amount_matches(isset($payment->amount) ? $payment->amount : null, $order)) {
            return array('reject', 'amount does not match');
        }
        $currency = isset($payment->currency) && is_string($payment->currency) ? strtoupper($payment->currency) : '';
        if ($currency !== strtoupper((string) $order->get_currency())) {
            return array('reject', 'currency does not match');
        }
        return array('accept', '');
    }

    /**
     * Relee el pedido desde la base, saltando la caché de objetos de esta petición, para
     * decidir con el estado real (otro proceso puede haberlo pagado o cancelado).
     *
     * @param int $order_id
     * @return WC_Order|null
     */
    private function reload_order($order_id)
    {
        $order_id = (int) $order_id;
        if (class_exists('\\Automattic\\WooCommerce\\Caches\\OrderCache') && function_exists('wc_get_container')) {
            try {
                wc_get_container()->get(\Automattic\WooCommerce\Caches\OrderCache::class)->remove($order_id);
            } catch (\Exception $e) {
                // Sin caché de pedidos que limpiar.
            }
        }
        // Con «HPOS Data Caching» (función experimental) el datastore sirve la fila desde su
        // propia caché: también se limpia, o la relectura devolvería el estado viejo.
        if (class_exists('\\Automattic\\WooCommerce\\Internal\\DataStores\\Orders\\OrdersTableDataStore') && function_exists('wc_get_container')) {
            try {
                $store = wc_get_container()->get(\Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore::class);
                if (method_exists($store, 'clear_cached_data')) {
                    $store->clear_cached_data(array($order_id));
                }
            } catch (\Exception $e) {
                // Sin datastore de HPOS que limpiar.
            }
        }
        clean_post_cache($order_id);
        $order = wc_get_order($order_id);
        return $order instanceof WC_Order ? $order : null;
    }

    /**
     * @param string $lock_name
     */
    private function release_order_lock($lock_name)
    {
        global $wpdb;
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock_name));
    }

    /**
     * Pedido al que se refiere una notificación: `custom` trae [id, llave] serializados
     * (o, en avisos antiguos, solo el id o la llave). Nunca lanza: `wc_get_order()` no
     * instancia objetos ni falla con un id inexistente.
     *
     * @param object $paymentResponse
     * @return WC_Order|null|false null si el pedido no existe; false si `custom` está malformado
     */
    private function get_order($paymentResponse)
    {
        $custom = isset($paymentResponse->custom) ? $paymentResponse->custom : null;
        // `custom` lo controla quien envía la petición: nunca se instancian objetos.
        if (is_string($custom) && is_serialized($custom)) {
            $custom = unserialize($custom, array('allowed_classes' => false));
            if (!is_array($custom) || 2 !== count($custom)) {
                return false;
            }
        }

        $order_id = 0;
        $order_key = '';
        if (is_numeric($custom)) {
            // Backwards comp for IPN requests
            $order_id = (int) $custom;
            $order_key = isset($paymentResponse->transaction_id) && is_scalar($paymentResponse->transaction_id) ? (string) $paymentResponse->transaction_id : '';
        } elseif (is_string($custom)) {
            $order_id = (int) $custom;
            $order_key = $custom;
        } elseif (is_array($custom) && 2 === count($custom)) {
            list($id, $key) = array_values($custom);
            if (!is_scalar($id) || !is_scalar($key)) {
                return false;
            }
            $order_id = (int) $id;
            $order_key = (string) $key;
        } else {
            return false;
        }

        $order = $order_id > 0 ? wc_get_order($order_id) : false;
        if (!($order instanceof WC_Order) && '' !== $order_key) {
            $by_key = (int) wc_get_order_id_by_order_key($order_key);
            $order = $by_key > 0 ? wc_get_order($by_key) : false;
        }

        return $order instanceof WC_Order ? $order : null;
    }

    /**
     * Admin Panel Options
     */
    public function admin_options()
    {
        // Interruptor de dos extremos: izquierda Embebido (marcado), derecha Redirección.
        echo '<style>
            .woocommerce table.form-table input.khipu-toggle { -webkit-appearance: none; appearance: none; position: relative; box-sizing: border-box; width: 240px; height: 34px; margin: 0; padding: 0; border: 0; border-radius: 17px; background: #e2e2e2; box-shadow: none; vertical-align: middle; cursor: pointer; font: 600 13px/34px sans-serif; }
            .woocommerce table.form-table input.khipu-toggle::before { content: "Redirección"; position: absolute; top: 3px; left: 3px; width: 116px; height: 28px; margin: 0; border-radius: 14px; background: #8347AD; color: #fff; text-align: center; font: 600 13px/28px sans-serif; transform: translateX(118px); transition: transform .2s; }
            .woocommerce table.form-table input.khipu-toggle::after { content: "Embebido"; position: absolute; top: 0; left: 0; width: 120px; height: 34px; color: #666; text-align: center; font: 600 13px/34px sans-serif; }
            .woocommerce table.form-table input.khipu-toggle:checked::before { content: "Embebido"; transform: translateX(0); }
            .woocommerce table.form-table input.khipu-toggle:checked::after { content: "Redirección"; left: auto; right: 0; }
            .woocommerce table.form-table input.khipu-toggle:disabled { opacity: .55; cursor: not-allowed; }
            .woocommerce table.form-table input.khipu-toggle:focus { outline: 2px solid #3CB4E5; outline-offset: 2px; box-shadow: none; }
        </style>';
        parent::admin_options();
        // Marca de que el interruptor se mostró habilitado: sin ella no se guarda (ver validate_embedded_field()).
        if ($this->embedded_available()) {
            echo '<input type="hidden" name="' . esc_attr($this->get_field_key('embedded') . '_present') . '" value="1" />';
        }
        // El sol y el peso argentino usan 2 decimales y el peso chileno 0: una tienda
        // que pasa a PEN o ARS con los decimales de CLP cobraría el monto redondeado.
        $decimal_currencies = array(
            'PEN' => __('soles (PEN)', 'woocommerce-khipu-gateway'),
            'ARS' => __('pesos argentinos (ARS)', 'woocommerce-khipu-gateway'),
        );
        $currency = get_woocommerce_currency();
        if (isset($decimal_currencies[$currency]) && 0 === absint(get_option('woocommerce_price_num_decimals', 2))) {
            ?>
            <div class="inline notice notice-warning">
                <p>
                    <strong><?php esc_html_e('Revisa los decimales de precio', 'woocommerce-khipu-gateway'); ?></strong>:
                    <?php echo esc_html(sprintf(
                        /* translators: %s: nombre de la moneda, p. ej. "soles (PEN)" */
                        __('La tienda está en %s con 0 decimales. Khipu cobraría el monto redondeado al entero. Configura 2 decimales en WooCommerce → Ajustes → General → Opciones de moneda.', 'woocommerce-khipu-gateway'),
                        $decimal_currencies[$currency]
                    )); ?>
                </p>
            </div>
            <?php
        }

        // Sección "Billetera de reversas" al final: saldo + estado del pedido
        // reversado (o placeholder si aún no hay credenciales configuradas).
        echo WC_Khipu_Refund_Admin::get_wallet_section_html(
            $this->api_key,
            WC_Khipu_Refund_Admin::configured_after_refund_status($this->id)
        );
    }

    /**
     * El campo "Estado del pedido reversado" (after_refund_status) se renderiza
     * en la sección "Billetera de reversas" (fuera de la tabla estándar de
     * WooCommerce, ver WC_Khipu_Refund_Admin::get_wallet_section_html()), así que
     * WooCommerce no lo guarda solo: lo persistimos manualmente acá.
     */
    public function process_admin_options()
    {
        // Medios consultados con las credenciales de antes de guardar: si no cambian y la
        // comprobación de abajo falla un momento, se siguen usando.
        $previous_fingerprint = WC_Khipu_Credentials::fingerprint($this->receiver_id, $this->api_key);
        $previous_cache = get_option('woocommerce_gateway_khipu_payment_methods');
        $saved = parent::process_admin_options();
        // El mismo request dibuja el panel de nuevo: se refrescan las credenciales del objeto.
        $this->init_settings();
        $this->receiver_id = $this->get_option('receiver_id');
        $this->secret = $this->get_option('secret');
        $this->api_key = $this->get_option('api_key');
        // La lista de medios se cachea 30 s sin distinguir credenciales: al
        // guardar el panel se descarta para que las casillas reflejen la cuenta nueva.
        delete_option('woocommerce_gateway_khipu_payment_methods');
        // Al guardar, el aviso de firmas que no coinciden se vuelve a contar desde cero.
        WC_Khipu_Credentials::record_signature_match();
        $last_good = null;
        if (is_array($previous_cache) && !empty($previous_cache['methods'])
            && hash_equals($previous_fingerprint, WC_Khipu_Credentials::fingerprint($this->receiver_id, $this->api_key))
        ) {
            $last_good = $previous_cache['methods'];
        }
        $this->validate_api_key($last_good);

        if (isset($_POST['khipu_after_refund_status'])) {
            $posted = wc_clean(wp_unslash($_POST['khipu_after_refund_status']));
            if (!in_array($posted, ['', 'wc-refunded'], true)) {
                $posted = 'wc-refunded';
            }
            $option_key = $this->get_option_key();
            $settings = get_option($option_key, []);
            if (!is_array($settings)) {
                $settings = [];
            }
            $settings['after_refund_status'] = $posted;
            update_option($option_key, $settings);
        }
        woocommerce_gateway_khipu_delete_legacy_settings();

        return $saved;
    }

    /**
     * Al guardar el panel se prueba la API key con una consulta de medios. Si la API la
     * acepta, Khipu vuelve a ofrecerse; si la rechaza, queda deshabilitado y se avisa en
     * el panel. Un error pasajero no cambia el estado: se avisa y se puede volver a guardar.
     *
     * @param array|object|null $last_good medios consultados antes con estas mismas credenciales
     */
    protected function validate_api_key($last_good = null)
    {
        if (!$this->receiver_id || !$this->api_key) {
            // Sin credenciales no hay API key que la API pueda rechazar.
            WC_Khipu_Credentials::clear_api_key_rejection();
            return;
        }
        $response = wp_remote_get($this->payment_methods_url(), array(
            'headers' => self::build_api_headers($this->api_key),
            'timeout' => 10,
        ));
        if (WC_Khipu_Credentials::check_response($response, '/v3/merchants/{id}/paymentMethods', $this->receiver_id, $this->api_key)) {
            if (class_exists('WC_Admin_Settings')) {
                WC_Admin_Settings::add_error(__('La API de Khipu rechazó la API key. Revisa que sea una API key vigente de tu cuenta de Khipu: mientras tanto, Khipu no aparece en el checkout.', 'woocommerce-khipu-gateway'));
            }
            return;
        }
        $methods = self::decode_payment_methods($response);
        if (null !== $methods) {
            WC_Khipu_Credentials::clear_api_key_rejection();
            update_option('woocommerce_gateway_khipu_payment_methods', array('methods' => $methods, 'ts' => time()));
            return;
        }
        // No se pudo comprobar: se anota el fallo para que el panel, que se dibuja en este
        // mismo request, no repita la consulta.
        $this->cache_payment_methods_failure($last_good);
        if (WC_Khipu_Credentials::is_api_key_rejected() && class_exists('WC_Admin_Settings')) {
            WC_Admin_Settings::add_error(__('No se pudo comprobar la API key con Khipu en este momento. Vuelve a guardar en unos minutos para habilitar Khipu.', 'woocommerce-khipu-gateway'));
        }
    }

    /**
     * Una respuesta que rechaza la API key en otra llamada se verifica con una consulta de
     * medios antes de marcarla: la marca queda solo si la consulta también la rechaza. Si la
     * consulta la acepta o no se puede hacer, no hay marca y la respuesta original sigue su
     * manejo de error habitual.
     *
     * @param array|WP_Error $response respuesta de la llamada original
     * @param string         $endpoint ruta de la llamada original (para el aviso y el log)
     * @return bool true si la API key quedó marcada como rechazada
     */
    private function confirm_api_key_rejection($response, $endpoint)
    {
        if (!WC_Khipu_Credentials::response_rejects_api_key($response)) {
            return false;
        }
        $check = wp_remote_get($this->payment_methods_url(), array(
            'headers' => self::build_api_headers($this->api_key),
            'timeout' => 10,
        ));
        if (!WC_Khipu_Credentials::response_rejects_api_key($check)) {
            return false;
        }
        return WC_Khipu_Credentials::check_response($response, $endpoint, $this->receiver_id, $this->api_key);
    }

    /**
     * Acción en segundo plano (WC_Khipu_Credentials::RECHECK_ACTION): vuelve a probar la API
     * key rechazada con una consulta de medios. Si la API la acepta, Khipu vuelve a
     * ofrecerse; si no, se prueba de nuevo en una hora. La primera prueba corre a los
     * 5 minutos de la marca.
     */
    public static function run_api_key_recheck()
    {
        if (!WC_Khipu_Credentials::is_api_key_rejected()) {
            return;
        }
        $settings = get_option(self::SETTINGS_OPTION, array());
        $receiver_id = is_array($settings) && isset($settings['receiver_id']) ? (string) $settings['receiver_id'] : '';
        $api_key = is_array($settings) && isset($settings['api_key']) ? (string) $settings['api_key'] : '';
        if ('' === $receiver_id || '' === $api_key) {
            WC_Khipu_Credentials::clear_api_key_rejection();
            return;
        }
        $response = wp_remote_get(self::payment_methods_url_for($receiver_id), array(
            'headers' => self::build_api_headers($api_key),
            'timeout' => 10,
        ));
        if (!WC_Khipu_Credentials::check_response($response, '/v3/merchants/{id}/paymentMethods', $receiver_id, $api_key)) {
            $methods = self::decode_payment_methods($response);
            if (null !== $methods) {
                WC_Khipu_Credentials::clear_api_key_rejection();
                update_option('woocommerce_gateway_khipu_payment_methods', array('methods' => $methods, 'ts' => time()));
                return;
            }
        }
        // Rechazo o error pasajero: la próxima prueba queda agendada.
        WC_Khipu_Credentials::schedule_recheck();
    }

    /** URL de la consulta de medios de pago de la cuenta. */
    private function payment_methods_url()
    {
        return self::payment_methods_url_for($this->receiver_id);
    }

    /** @param string $receiver_id */
    private static function payment_methods_url_for($receiver_id)
    {
        return 'https://payment-api.khipu.com/v3/merchants/' . rawurlencode((string) $receiver_id) . '/paymentMethods';
    }

    /**
     * Los medios de una respuesta de la consulta: solo un 200 con JSON (objeto o lista).
     *
     * @param array|WP_Error $http_response
     * @return array|object|null null si la respuesta no sirve
     */
    private static function decode_payment_methods($http_response)
    {
        if (is_wp_error($http_response) || 200 !== (int) wp_remote_retrieve_response_code($http_response)) {
            return null;
        }
        $decoded = json_decode((string) wp_remote_retrieve_body($http_response));
        return (is_array($decoded) || is_object($decoded)) ? $decoded : null;
    }

    function get_payment_methods()
    {
        $response = get_option('woocommerce_gateway_khipu_payment_methods');
        if (!$this->receiver_id || !$this->api_key) {
            return null;
        }
        // La API rechazó la API key: no hay medios ni se consulta desde aquí. La vuelve a probar
        // run_api_key_recheck() (a los 5 minutos y después cada hora), y el panel al guardar.
        if (WC_Khipu_Credentials::is_api_key_rejected()) {
            return null;
        }

        // Tras un fallo, la espera la fija cache_payment_methods_failure(); tras un éxito, 30 s.
        $failed_wait = (is_array($response) && !empty($response['wait'])) ? (int) $response['wait'] : 0;
        $wait = $failed_wait > 0 ? $failed_wait : 30;
        if (!$response || !$response['ts'] || (time() - (int)$response['ts']) > $wait) {
            // Último resultado bueno: si Khipu falla un momento, el checkout no pierde sus medios.
            $last_good = (is_array($response) && !empty($response['methods'])) ? $response['methods'] : null;
            unset($response);

            // --- reemplazo de cURL por WP HTTP API ---
            $headers = self::build_api_headers($this->api_key);

            $http_response = wp_remote_get( $this->payment_methods_url(), array(
                'headers' => $headers,
                'timeout' => 20,
            ) );

            if ( is_wp_error( $http_response ) ) {
                if ( function_exists( 'wc_get_logger' ) ) {
                    wc_get_logger()->error(
                        sprintf( 'Khipu API error: %s', $http_response->get_error_message() ),
                        array( 'source' => 'khipu' )
                    );
                }
                $this->cache_payment_methods_failure($last_good, $failed_wait);
                return $last_good;
            }

            if (WC_Khipu_Credentials::check_response($http_response, '/v3/merchants/{id}/paymentMethods', $this->receiver_id, $this->api_key)) {
                delete_option('woocommerce_gateway_khipu_payment_methods');
                return null;
            }

            $methods = self::decode_payment_methods($http_response);
            if (null !== $methods) {
                $response = array();
                $response['methods'] = $methods;
                $response['ts'] = time();
                update_option('woocommerce_gateway_khipu_payment_methods', $response);
            } else {
                if ( function_exists( 'wc_get_logger' ) ) {
                        wc_get_logger()->error(
                            sprintf( 'Error en la solicitud a Khipu API: HTTP code %d', (int) wp_remote_retrieve_response_code( $http_response ) ),
                            array( 'source' => 'khipu' )
                        );
                    }
                $this->cache_payment_methods_failure($last_good, $failed_wait);
                return $last_good;
            }
        }
        return $response['methods'];
    }

    /** Espera máxima entre consultas de medios mientras Khipu siga fallando. */
    const PAYMENT_METHODS_MAX_WAIT = 900;

    /**
     * Cachea el fallo de la consulta de medios (misma opción que el éxito) para no
     * repetir la llamada por cada pasarela ni en cada request. La espera empieza en
     * 30 s y se duplica con cada fallo seguido, hasta 15 min; un éxito la reinicia.
     * Conserva el último resultado bueno, si lo hay.
     *
     * @param array|null $last_good
     * @param int        $previous_wait espera que se acaba de cumplir
     */
    private function cache_payment_methods_failure($last_good = null, $previous_wait = 0)
    {
        $wait = $previous_wait > 0 ? min(self::PAYMENT_METHODS_MAX_WAIT, $previous_wait * 2) : 30;
        update_option('woocommerce_gateway_khipu_payment_methods', array('methods' => $last_good, 'ts' => time(), 'wait' => $wait));
    }

    function get_payment_method_icon($id)
    {
        // Ícono propio del plugin, igual en todos los países (LigoPay aún no tiene: '').
        return static::ICON_FILE ? plugins_url('assets/img/' . static::ICON_FILE, WC_KHIPU_PLUGIN_FILE) : '';
    }

    /**
     * URL del ícono de una pasarela para Blocks ('' si no tiene).
     */
    public static function blocks_icon($gateway_id)
    {
        $gateways = function_exists('WC') && WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();
        return isset($gateways[$gateway_id]) ? (string) $gateways[$gateway_id]->icon : '';
    }

    /**
     * Ids de medios de pago que la cuenta debe tener para ofrecer este gateway.
     *
     * Cada fila del checkout exige su propio medio, en cualquier moneda: en
     * Perú (PEN) la transferencia manual y LigoPay son filas distintas.
     *
     * @param string $currency   moneda de la tienda (no cambia el medio exigido)
     * @param string $default_id medio propio del gateway (ej. REGULAR_TRANSFER)
     * @return string[]
     */
    public static function required_method_ids($currency, $default_id)
    {
        return array($default_id);
    }

    /**
     * @param object|null $methods respuesta de /paymentMethods
     * @param string[]    $ids
     * @return bool
     */
    public static function methods_include_any($methods, array $ids)
    {
        if (!$methods || empty($methods->paymentMethods)) {
            return false;
        }
        foreach ($methods->paymentMethods as $paymentMethod) {
            // Un elemento sin id (respuesta rara de Khipu) no debe romper el plugin.
            if (is_object($paymentMethod) && isset($paymentMethod->id) && in_array($paymentMethod->id, $ids, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * URL a la que se redirige al comprador tras crear el pago: la URL propia
     * del medio de este gateway (transfer_url, simplified_transfer_url,
     * ligopay_url, nave_url), también en PEN. Sin ella no se improvisa otra.
     *
     * @param object|string $response respuesta de POST /payments
     * @param string        $currency moneda de la tienda (no cambia la URL)
     * @param string        $own_key  propiedad propia del gateway
     * @return string|null
     */
    public static function select_redirect_url($response, $currency, $own_key)
    {
        if (is_object($response) && !empty($response->$own_key)) {
            $url = (string) $response->$own_key;
            return WC_Khipu_Methods::is_khipu_url($url) ? $url : null;
        }
        return null;
    }

    /**
     * Ids de los medios que la cuenta de cobro tiene habilitados en Khipu.
     *
     * @return string[]
     */
    protected function account_method_ids()
    {
        return WC_Khipu_Methods::account_method_ids($this->get_payment_methods());
    }

    /**
     * Campo "Medios de pago a mostrar": una casilla por medio de la cuenta.
     */
    public function generate_khipu_methods_html($key, $data)
    {
        $field_key = $this->get_field_key($key);
        $saved = $this->get_option($key);
        $ids = $this->is_configured() ? $this->account_method_ids() : array();
        $record = $ids ? $this->reviewed_record() : null;

        ob_start();
        ?>
        <tr valign="top">
            <th scope="row" class="titledesc"><label><?php echo wp_kses_post($data['title']); ?> <?php echo wc_help_tip(__('Marca los medios de pago de tu cuenta que quieres ofrecer. Cada medio marcado aparece como una opción en el checkout.', 'woocommerce-khipu-gateway')); // phpcs:ignore WordPress.Security.EscapeOutput ?></label></th>
            <td class="forminp">
                <fieldset>
                    <?php if (!$this->is_configured()) : ?>
                        <p class="description"><?php esc_html_e('Guarda tus credenciales para ver los medios de pago disponibles en tu cuenta.', 'woocommerce-khipu-gateway'); ?></p>
                    <?php elseif (empty($ids)) : ?>
                        <p class="description"><?php esc_html_e('No se pudieron consultar los medios de pago de tu cuenta. Se conserva la selección guardada.', 'woocommerce-khipu-gateway'); ?></p>
                    <?php else : ?>
                        <input type="hidden" name="<?php echo esc_attr($field_key . '_present'); ?>" value="1" />
                        <?php foreach ($ids as $id) :
                            $is_new = !WC_Khipu_Methods::is_reviewed($id, $record, $this->receiver_id); ?>
                            <input type="hidden" name="<?php echo esc_attr($field_key . '_shown'); ?>[]" value="<?php echo esc_attr($id); ?>" />
                            <label style="display:block;margin-bottom:4px">
                                <input type="checkbox" name="<?php echo esc_attr($field_key); ?>[]" value="<?php echo esc_attr($id); ?>" <?php checked(!$is_new && WC_Khipu_Methods::is_selected($id, $saved)); ?> />
                                <?php echo esc_html(WC_Khipu_Methods::label($id)); ?>
                                <?php if ($is_new) : ?>
                                    <span class="khipu-method-new" style="display:inline-block;margin-left:6px;padding:0 6px;border-radius:3px;background:#8347AD;color:#fff;font-size:11px;line-height:18px"><?php esc_html_e('Nuevo', 'woocommerce-khipu-gateway'); ?></span>
                                    <span class="description"><?php esc_html_e('Khipu habilitó este medio en tu cuenta. No se muestra en el checkout hasta que lo marques y guardes.', 'woocommerce-khipu-gateway'); ?></span>
                                <?php endif; ?>
                            </label>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </fieldset>
            </td>
        </tr>
        <?php
        return ob_get_clean();
    }

    /**
     * Guarda la selección. Si el campo no se mostró (sin credenciales o API
     * caída) se conserva lo guardado; mostrarlo y desmarcar todo guarda [].
     */
    public function validate_khipu_methods_field($key, $value)
    {
        $field_key = $this->get_field_key($key);
        if (empty($_POST[$field_key . '_present'])) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce valida el nonce antes de process_admin_options().
            return $this->get_option($key);
        }
        $ids = $this->account_method_ids();
        if (empty($ids)) {
            // La API no respondió justo al guardar: se conserva lo guardado en vez de borrar la selección.
            return $this->get_option($key);
        }
        // Lo que el panel mostró queda revisado (marcado o no). Un medio que apareció entre
        // mostrar y guardar no estaba en pantalla: sigue sin revisar.
        $shown = isset($_POST[$field_key . '_shown']) && is_array($_POST[$field_key . '_shown']) ? array_map('wc_clean', wp_unslash($_POST[$field_key . '_shown'])) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $shown = array_values(array_intersect($ids, $shown));
        $record = $this->reviewed_record();
        update_option(self::REVIEWED_OPTION, WC_Khipu_Methods::add_reviewed($record, $this->receiver_id, $shown), false);
        // Solo se puede marcar lo que se mostró.
        return WC_Khipu_Methods::normalize_selection(is_array($value) ? array_values(array_intersect($value, $shown)) : $value, $ids);
    }

    /**
     * Guarda el interruptor "Modo de pago". Si no estaba disponible al mostrar el
     * formulario (la cuenta no tiene ningún medio de Khipu Web, o todavía no hay
     * credenciales) el campo sale deshabilitado y el navegador no lo envía:
     * WooCommerce lo leería como "no" y pisaría el ajuste al guardar cualquier otro
     * campo. En ese caso se conserva lo guardado.
     */
    public function validate_embedded_field($key, $value)
    {
        // Solo vale lo que llegó si el formulario mostró el interruptor habilitado
        // (admin_options() imprime la marca `_present` en ese caso). Sin la marca el
        // campo no se podía tocar: se conserva lo guardado (o el valor por defecto).
        $marker = $this->get_field_key($key) . '_present';
        if (empty($_POST[$marker])) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce valida el nonce antes de process_admin_options().
            return isset($this->settings[$key]) ? $this->settings[$key] : 'yes';
        }
        return is_null($value) ? 'no' : 'yes';
    }

    // ------------------------------------------------------------------
    // Pago embebido (KWS) y redirección
    // ------------------------------------------------------------------

    const KWS_SCRIPT_URL = 'https://js.khipu.com/v1/kws.js';
    const META_PAYMENT_ID = '_khipu_payment_id';
    const META_PAYMENT_URL = '_khipu_payment_url';
    const META_PAYMENT_TOTAL = '_khipu_payment_total';
    const META_PAYMENT_METHOD = '_khipu_payment_method';
    const META_PAYMENT_OWN_URL = '_khipu_payment_own_url';
    const META_PAYMENT_RECEIVER = '_khipu_payment_receiver';
    /** Cobros pagados avisados con el pedido ya cancelado (para anotar cada uno una sola vez). */
    const META_PAID_WHILE_CANCELLED = '_khipu_paid_while_cancelled';
    /** Cobros pagados avisados con el pedido ya pagado con otro (para anotar cada uno una sola vez). */
    const META_PAID_TWICE = '_khipu_paid_twice';
    const AJAX_CANCEL_ACTION = 'khipu_embedded_cancel';

    /**
     * Pago embebido (casilla del panel, activa por defecto): solo para los medios que
     * existen en Khipu Web (transferencia simplificada, LigoPay y NAVE). La transferencia
     * normal siempre redirige.
     */
    public function is_embedded()
    {
        return WC_Khipu_Methods::opens_in_khipu_web(static::METHOD_ID) && 'yes' === $this->get_option('embedded', 'yes');
    }

    /**
     * DELETE /v3/payments/{id}. Devuelve el código HTTP (0 si no hubo respuesta).
     */
    public function delete_payment($payment_id)
    {
        $response = wp_remote_request('https://payment-api.khipu.com/v3/payments/' . rawurlencode($payment_id), array(
            'method'  => 'DELETE',
            'headers' => self::build_api_headers($this->api_key),
            'timeout' => 20,
        ));
        if (is_wp_error($response)) {
            if (function_exists('wc_get_logger')) {
                wc_get_logger()->error(sprintf('Khipu delete payment: %s', $response->get_error_message()), array('source' => 'khipu'));
            }
            return 0;
        }
        return (int) wp_remote_retrieve_response_code($response);
    }

    /**
     * Decide qué hacer con un pago ya creado, mirando primero el código HTTP de
     * GET /v3/payments/{id} y recién después el `status` del cobro (un error de Khipu
     * también trae un campo `status`, con el código HTTP: no es un estado de cobro):
     *  - 'reuse'       sigue 'pending' y vigente, o no se pudo saber su estado (red
     *                  caída, 403, 404, 429, 5xx, respuesta rara): ante la duda no se
     *                  toca. El 403 es de la API key (falta, es inválida o no se pudo
     *                  verificar) y un 404 puede venir de una ruta o de un proxy:
     *                  ninguno dice nada del cobro (un cobro que no existe responde 400);
     *  - 'new'         ya no se puede pagar: Khipu respondió bien y el cobro está
     *                  'deleted' o 'expired', o 'pending' ya vencido;
     *  - 'in_progress' Khipu respondió bien y el cobro está 'verifying' o 'done': no
     *                  se borra ni se crea otro, para no cobrar dos veces;
     *  - 'foreign'     Khipu respondió 400: el cobro no existe o es de otra cuenta de
     *                  cobro (Khipu responde 400 en los dos casos; no se decide por el
     *                  texto del mensaje). No se puede borrar ni reutilizar, se ignora.
     */
    private function payment_state($payment_id)
    {
        $response = wp_remote_get('https://payment-api.khipu.com/v3/payments/' . rawurlencode($payment_id), array(
            'headers' => self::build_api_headers($this->api_key),
            'timeout' => 20,
        ));
        if (is_wp_error($response)) {
            return 'reuse';
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        if (400 === $code) {
            return 'foreign';
        }
        if ($code < 200 || $code >= 300) {
            return 'reuse';
        }
        $payment = json_decode(wp_remote_retrieve_body($response));
        if (!is_object($payment) || !isset($payment->status) || !is_string($payment->status)) {
            return 'reuse';
        }
        if ('pending' === $payment->status) {
            if (!empty($payment->expires_date)) {
                $expires = strtotime((string) $payment->expires_date);
                if (false !== $expires && $expires <= time()) {
                    return 'new';
                }
            }
            return 'reuse';
        }
        if (in_array($payment->status, array('deleted', 'expired'), true)) {
            return 'new';
        }
        if (in_array($payment->status, array('verifying', 'done'), true)) {
            return 'in_progress';
        }
        return 'reuse';
    }

    /**
     * Estado del cobro guardado en el pedido (ver payment_state()). Si el pedido recuerda
     * con qué cuenta de cobro se creó y no es la actual, es 'foreign' sin preguntarle a
     * Khipu. Los cobros creados antes de guardar ese dato se resuelven por la respuesta.
     */
    private function stored_payment_state($order, $payment_id)
    {
        $receiver = (string) $order->get_meta(self::META_PAYMENT_RECEIVER);
        if ('' !== $receiver && $receiver !== (string) $this->receiver_id) {
            return 'foreign';
        }
        return $this->payment_state($payment_id);
    }

    /** Metadatos del cobro de Khipu guardados en el pedido. */
    private static function payment_meta_keys()
    {
        return array(self::META_PAYMENT_ID, self::META_PAYMENT_URL, self::META_PAYMENT_OWN_URL, self::META_PAYMENT_TOTAL, self::META_PAYMENT_METHOD, self::META_PAYMENT_RECEIVER);
    }

    /**
     * Crea el pago en Khipu UNA sola vez por pedido y medio (guarda payment_id
     * en meta). Si ya existe, el pedido sigue pendiente, el total no cambió y
     * el medio es el mismo, lo reutiliza. Si ya está pagado o en verificación no
     * hace nada (avisa al comprador). Si hay que crear uno nuevo (otro
     * medio u otro total), el anterior se borra en Khipu para que no quede
     * pagable junto al nuevo. Un cobro que no existe o es de otra cuenta ('foreign')
     * se olvida sin intentar borrarlo y se crea uno nuevo.
     *
     * @return array{payment_id:string,url:string,own_url:string}|string  string = HTML de error
     *         url = URL para el modal o el respaldo (la del medio, o la página general del pago);
     *         own_url = URL propia del medio ('' si Khipu no la entregó).
     */
    protected function get_or_create_payment($order)
    {
        // Con la API key rechazada no se consulta ni se crea nada en Khipu.
        if (WC_Khipu_Credentials::is_api_key_rejected()) {
            return "<div class='woocommerce-error'>" . esc_html__('Khipu no está disponible en este momento. Elige otro medio de pago.', 'woocommerce-khipu-gateway') . "</div>";
        }
        $total = (string) $order->get_total();
        $pid   = $order->get_meta(self::META_PAYMENT_ID);
        $url   = $order->get_meta(self::META_PAYMENT_URL);
        $state = $pid ? $this->stored_payment_state($order, $pid) : 'new';

        if ('in_progress' === $state) {
            return "<div class='woocommerce-info'>" . esc_html__('Tu pago está en verificación. Te avisaremos cuando Khipu lo confirme; no es necesario que pagues de nuevo.', 'woocommerce-khipu-gateway') . '</div>';
        }

        if ($pid && $url && 'reuse' === $state
            && $order->has_status(array('pending', 'failed'))
            && (string) $order->get_meta(self::META_PAYMENT_TOTAL) === $total
            && static::METHOD_ID === $order->get_meta(self::META_PAYMENT_METHOD)
        ) {
            return array('payment_id' => $pid, 'url' => $url, 'own_url' => (string) $order->get_meta(self::META_PAYMENT_OWN_URL));
        }

        if ('foreign' === $state) {
            // No existe o es de otra cuenta: no se puede borrar. Se olvida para no volver a consultarlo.
            foreach (self::payment_meta_keys() as $meta) {
                $order->delete_meta_data($meta);
            }
            $order->add_order_note(sprintf('Khipu: el cobro anterior %s no existe en Khipu o es de otra cuenta de cobro; se crea uno nuevo.', $pid));
            $order->save();
        } elseif ($pid && 'new' !== $state) {
            // El pago anterior sigue vivo en Khipu (otro medio u otro total). Mejor esfuerzo: si Khipu no acepta borrarlo, queda una nota.
            $code = $this->delete_payment($pid);
            if (!($code >= 200 && $code < 300)) {
                $order->add_order_note(sprintf('Khipu: no se pudo borrar el cobro anterior %s (HTTP %d) al crear uno nuevo.', $pid, $code));
            }
        }

        $response = $this->create_payment($order->get_id());
        if (!is_object($response)) {
            return $response ? (string) $response : "<div class='woocommerce-error'>Error: No se pudo crear el pago.</div>";
        }
        if (empty($response->payment_id)) {
            return "<div class='woocommerce-error'>Error: respuesta inesperada de Khipu al crear el pago.</div>";
        }
        // URL de respaldo si el modal no carga: la del medio, o la página general del pago.
        $own = (string) self::select_redirect_url($response, get_woocommerce_currency(), static::URL_FIELD);
        $url = $own;
        if ('' === $url && !empty($response->payment_url)) {
            $url = (string) $response->payment_url;
        }
        $order->update_meta_data(self::META_PAYMENT_ID, $response->payment_id);
        $order->update_meta_data(self::META_PAYMENT_URL, $url);
        $order->update_meta_data(self::META_PAYMENT_OWN_URL, $own);
        $order->update_meta_data(self::META_PAYMENT_TOTAL, $total);
        $order->update_meta_data(self::META_PAYMENT_METHOD, static::METHOD_ID);
        $order->update_meta_data(self::META_PAYMENT_RECEIVER, (string) $this->receiver_id);
        $order->save();
        return array('payment_id' => $response->payment_id, 'url' => $url, 'own_url' => $own);
    }

    /**
     * Página de pago del pedido (hook woocommerce_receipt_{id}). Sirve para el
     * checkout clásico y para el de Blocks: ambos terminan aquí vía process_payment().
     * En ambos modos el pago se crea una sola vez por pedido y medio.
     */
    protected function render_receipt($order_id)
    {
        $order = wc_get_order($order_id);
        if (!$order) {
            echo "<div class='woocommerce-error'>Error: pedido no encontrado.</div>";
            return;
        }
        // Normalmente ya lo resolvió filter_receipt_template(); esto cubre una plantilla
        // que llame al hook por su cuenta. Sin permiso no se crea ni se muestra el cobro.
        if (!self::customer_can_pay($order)) {
            echo self::denied_receipt_html($order); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escapado al armarlo.
            return;
        }
        $payment = $this->get_or_create_payment($order);
        if (!is_array($payment)) {
            echo $payment;
            return;
        }

        if (!$this->is_embedded()) {
            // Redirección: se manda al comprador a la URL de este medio.
            $url = $payment['own_url'];
            if ('' === $url) {
                echo "<div class='woocommerce-error'>" . esc_html(sprintf(
                    /* translators: %s: nombre del medio de pago */
                    __('Khipu no entregó la dirección de pago para %s. Intenta con otro medio de pago.', 'woocommerce-khipu-gateway'),
                    WC_Khipu_Methods::label(static::METHOD_ID)
                )) . '</div>';
                return;
            }
            if (!headers_sent()) {
                wp_redirect($url);
                exit;
            }
            // El tema ya imprimió salida: se redirige desde el navegador.
            echo '<p><a href="' . esc_url($url) . '">' . esc_html__('Continuar con Khipu', 'woocommerce-khipu-gateway') . '</a></p>';
            echo '<script>window.location.href = ' . wp_json_encode(esc_url_raw($url)) . ';</script>';
            return;
        }

        // Respaldo si Khipu Web no carga: la misma dirección del medio
        // que usa el modo Redirección y, si Khipu no la entregó, la general del cobro.
        // Vienen de Khipu: solo se usan si son de Khipu (https).
        $fallback_url = '';
        foreach (array($payment['own_url'], $payment['url']) as $candidate) {
            if (WC_Khipu_Methods::is_khipu_url($candidate)) {
                $fallback_url = $candidate;
                break;
            }
        }
        $file = dirname(WC_KHIPU_PLUGIN_FILE) . '/assets/js/khipu-embedded.js';
        wp_enqueue_script(
            'khipu-embedded',
            plugins_url('assets/js/khipu-embedded.js', WC_KHIPU_PLUGIN_FILE),
            array(),
            file_exists($file) ? (string) filemtime($file) : self::PLUGIN_VERSION, // versionado: evita JS viejo en caché
            true
        );

        printf(
            '<div id="khipu-web-root" data-payment-id="%s" data-return-url="%s" data-fallback-url="%s" data-cart-url="%s" data-ajax-url="%s" data-cancel-action="%s" data-order-id="%d" data-order-key="%s" data-nonce="%s" data-kws-url="%s"></div>',
            esc_attr($payment['payment_id']),
            esc_url($this->get_return_url($order)),
            esc_url($fallback_url),
            esc_url(wc_get_cart_url()),
            esc_url(admin_url('admin-ajax.php')),
            esc_attr(self::AJAX_CANCEL_ACTION),
            (int) $order->get_id(),
            esc_attr($order->get_order_key()),
            esc_attr(wp_create_nonce(self::AJAX_CANCEL_ACTION . '_' . $order->get_id())),
            esc_url(self::KWS_SCRIPT_URL)
        );
        echo '<p class="khipu-embedded-msg">' . esc_html__('Abriendo Khipu para completar tu pago...', 'woocommerce-khipu-gateway')
            . ' <a href="' . esc_url($fallback_url) . '">' . esc_html__('Si no se abre, haz clic aquí.', 'woocommerce-khipu-gateway') . '</a></p>';
    }

    /**
     * Quién puede ver el pago de un pedido y cancelarlo desde el modal. Es la regla de la
     * página «Pagar pedido» de WooCommerce (permiso `pay_for_order`): el pedido de un
     * cliente registrado solo lo paga ese cliente con su sesión; el de un invitado, quien
     * tenga la llave del pedido (la llave se revisa aparte, como hoy).
     */
    public static function customer_can_pay($order)
    {
        if (!$order->get_user_id()) {
            return true;
        }
        return current_user_can('pay_for_order', $order->get_id());
    }

    /**
     * Lo que ve quien abre el pago de un pedido que no es suyo: sin datos del pedido. Sin
     * sesión se le pide iniciarla (como WooCommerce en «Pagar pedido»).
     */
    public static function denied_receipt_html($order)
    {
        if (!is_user_logged_in()) {
            $html = "<div class='woocommerce-info'>" . esc_html__('Inicia sesión con la cuenta con la que hiciste el pedido para continuar con el pago.', 'woocommerce-khipu-gateway') . '</div>';
            if (function_exists('woocommerce_login_form')) {
                ob_start();
                woocommerce_login_form(array('redirect' => $order->get_checkout_payment_url(true)));
                $html .= ob_get_clean();
            }
            return $html;
        }
        return "<div class='woocommerce-error'>" . esc_html__('Este pedido no se puede pagar desde tu cuenta. Si necesitas ayuda, contáctanos.', 'woocommerce-khipu-gateway') . '</div>';
    }

    /**
     * Filtro wc_get_template: en la página de pago de un pedido de Khipu, si quien la abre no
     * puede pagarlo, se reemplaza la plantilla checkout/order-receipt.php (número, fecha,
     * total y medio del pedido, y después el modal) por el aviso de denied_receipt_html().
     */
    public static function filter_receipt_template($template, $template_name, $args)
    {
        if ('checkout/order-receipt.php' !== $template_name || !is_array($args) || !isset($args['order']) || !($args['order'] instanceof WC_Order)) {
            return $template;
        }
        if (!in_array($args['order']->get_payment_method(), self::GATEWAY_IDS, true) || self::customer_can_pay($args['order'])) {
            return $template;
        }
        return dirname(__FILE__) . '/order-receipt-denied.php';
    }

    /**
     * AJAX (logueado o invitado): solo se llama cuando KWS devuelve ERROR o el
     * comprador abandona. Borra el cobro en Khipu, cancela el pedido y devuelve al carrito.
     */
    public static function ajax_cancel()
    {
        $order_id = isset($_POST['order_id']) ? absint($_POST['order_id']) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- el nonce se verifica abajo.
        $key      = isset($_POST['order_key']) ? wc_clean(wp_unslash($_POST['order_key'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $nonce    = isset($_POST['nonce']) ? sanitize_text_field(wp_unslash($_POST['nonce'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing

        if (!$order_id || !wp_verify_nonce($nonce, self::AJAX_CANCEL_ACTION . '_' . $order_id)) {
            wp_send_json_error(array('message' => 'invalid_nonce'), 403);
        }
        $order = wc_get_order($order_id);
        if (!$order || !hash_equals((string) $order->get_order_key(), (string) $key)) {
            wp_send_json_error(array('message' => 'invalid_order'), 403);
        }
        // La llave no basta para el pedido de un cliente registrado: solo lo cancela ese cliente.
        if (!self::customer_can_pay($order)) {
            wp_send_json_error(array('message' => 'not_allowed'), 403);
        }
        $gateways = WC()->payment_gateways()->payment_gateways();
        $gateway  = isset($gateways[$order->get_payment_method()]) ? $gateways[$order->get_payment_method()] : null;
        if (!($gateway instanceof WC_Gateway_khipu_abstract)) {
            wp_send_json_error(array('message' => 'invalid_gateway'), 400);
        }

        // Khipu Web puede avisar dos veces del mismo cierre: la segunda llamada responde lo
        // mismo que la primera, sin volver a borrar ni cancelar.
        $cart_redirect = add_query_arg('khipu_cancelled', '1', wc_get_cart_url());
        if ($order->has_status('cancelled')) {
            wp_send_json_success(array('redirect' => $cart_redirect));
        }
        if (!$order->has_status(array('pending', 'failed'))) {
            // Ya pagado o procesado: no se toca; el comprador va a la página del pedido.
            wp_send_json_error(array('message' => 'order_not_open', 'redirect' => $gateway->get_return_url($order)));
        }

        // Primero se le pregunta a Khipu por el cobro; el DELETE solo no alcanza para decidir:
        // Khipu responde 400 tanto a un cobro de otra cuenta como a uno ya pagado.
        $pid = $order->get_meta(self::META_PAYMENT_ID);
        $foreign = false;
        if ($pid) {
            $state = $gateway->stored_payment_state($order, $pid);
            if ('in_progress' === $state) {
                // Pagado o en verificación: no se borra ni se cancela, el webhook decide.
                wp_send_json_error(array('message' => 'payment_in_progress', 'redirect' => $gateway->get_return_url($order)));
            }
            $foreign = 'foreign' === $state;
            if ('reuse' === $state) {
                // Sigue pendiente (o no se pudo saber): se borra, y si Khipu no acepta el pedido queda como está.
                $code = $gateway->delete_payment($pid);
                if (!($code >= 200 && $code < 300)) {
                    $order->add_order_note(sprintf('Khipu: no se pudo borrar el cobro %s (HTTP %d); pedido sin cancelar.', $pid, $code));
                    wp_send_json_error(array('message' => 'delete_failed', 'redirect' => $gateway->get_return_url($order)));
                }
            }
            // 'new' (borrado o vencido en Khipu) y 'foreign' (no existe o es de otra cuenta): no hay nada que borrar.
        }

        // El pedido se cancela bajo el mismo candado que usa el webhook y releyéndolo: dos
        // avisos simultáneos no lo cancelan dos veces, y un pago que entró mientras tanto
        // no se pisa. La llamada a Khipu queda fuera del candado para no hacer esperar al
        // aviso de pago.
        global $wpdb;
        $lock_name = 'khipu_order_' . $order->get_id();
        if ('1' !== (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock_name))) {
            wp_send_json_error(array('message' => 'order_busy', 'redirect' => $gateway->get_return_url($order)));
        }
        $fresh = $gateway->reload_order($order->get_id());
        if ($fresh) {
            $order = $fresh;
        }
        if ($order->has_status('cancelled')) {
            $gateway->release_order_lock($lock_name);
            wp_send_json_success(array('redirect' => $cart_redirect));
        }
        if (!$order->has_status(array('pending', 'failed'))) {
            $gateway->release_order_lock($lock_name);
            wp_send_json_error(array('message' => 'order_not_open', 'redirect' => $gateway->get_return_url($order)));
        }

        foreach (self::payment_meta_keys() as $meta) {
            $order->delete_meta_data($meta);
        }
        $order->save();
        $order->update_status('cancelled', $foreign
            ? sprintf('Khipu: el cliente no completó el pago. El cobro %s no existe en Khipu o es de otra cuenta de cobro; no se eliminó.', $pid)
            : __('Khipu: el cliente no completó el pago; cobro eliminado en Khipu.', 'woocommerce-khipu-gateway'));
        $gateway->release_order_lock($lock_name);

        wp_send_json_success(array('redirect' => $cart_redirect));
    }

    /**
     * Aviso en el carrito tras cancelar (wc_add_notice no funciona dentro de admin-ajax).
     */
    public static function maybe_show_cancel_notice()
    {
        if (is_admin() || !WC()->session) {
            return;
        }
        if (isset($_GET['khipu_cancelled']) && function_exists('wc_add_notice') && !wc_has_notice(self::cancel_notice_text(), 'error')) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            wc_add_notice(self::cancel_notice_text(), 'error');
        }
    }

    private static function cancel_notice_text()
    {
        return __('El pago con Khipu no se completó y tu pedido fue cancelado. Puedes intentar de nuevo.', 'woocommerce-khipu-gateway');
    }

    function is_payment_method_available_in_khipu($id)
    {
        $methods = $this->get_payment_methods();
        if (!$methods) {
            return false;
        }
        foreach ($methods->paymentMethods as $paymentMethod) {
            if (strcmp($paymentMethod->id, $id) == 0) {
                return true;
            }
        }
    }
}

if (!function_exists('woocommerce_gateway_khipu_delete_legacy_settings')) {
    /**
     * Borra la configuración por pasarela de las versiones anteriores a 4.3.0 si el panel
     * único ya tiene credenciales completas. Ver WC_Gateway_khipu_abstract::delete_legacy_settings().
     *
     * @return bool
     */
    function woocommerce_gateway_khipu_delete_legacy_settings()
    {
        return WC_Gateway_khipu_abstract::delete_legacy_settings();
    }
}
