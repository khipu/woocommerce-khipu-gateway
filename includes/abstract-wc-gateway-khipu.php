<?php

if ( ! defined( 'ABSPATH' ) ) { exit; }

abstract class WC_Gateway_khipu_abstract extends WC_Payment_Gateway
{
    const PLUGIN_VERSION = '4.3.4';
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

    /** Máximo que acepta Khipu en el asunto del cobro (`subject`). */
    const PAYMENT_SUBJECT_MAX_CHARS = 255;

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
        $this->receiver_id = $this->get_option('receiver_id');
        $this->secret = $this->get_option('secret');
        $this->api_key = $this->get_option('api_key');
        // Nombre y descripción de la fila de la tabla de medios. Sin tabla todavía (tienda que
        // actualiza, Khipu sin responder) se usan los de 4.3.x, que son los mismos que la
        // migración copia a la tabla.
        $row = WC_Khipu_Methods_Table::find_row($this->stored_methods_table(), static::METHOD_ID);
        $this->title = $row ? $row['title'] : WC_Khipu_Methods::compose_title($this->get_option('title'), static::METHOD_ID);
        $this->description = $row ? $row['description'] : $this->legacy_description();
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
     * corte y transferencia manual desde el corte; ver WC_Khipu_Methods::PEN_SPLIT).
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
     * transferencia manual no hay nada que embeber.
     */
    public function embedded_available()
    {
        $ok = $this->is_configured()
            && self::methods_include_any($this->get_payment_methods(), WC_Khipu_Methods::KHIPU_WEB_METHODS);
        return (bool) apply_filters('woocommerce_khipu_embedded_available', $ok);
    }

    /**
     * «Modo de pago» de 4.3.x (lo usan la migración a la tabla y el respaldo sin tabla): sin
     * ningún medio de Khipu Web en la cuenta se fuerza a redirección, sin importar lo guardado.
     */
    public function get_option($key, $empty_value = null)
    {
        if ('embedded' === $key && !$this->embedded_available()) {
            return 'no';
        }
        return parent::get_option($key, $empty_value);
    }

    /**
     * Formulario único: lo muestra la pasarela anfitriona (transferencia manual).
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
            'methods_table' => array(
                'title' => __('Medios de pago', 'woocommerce-khipu-gateway'),
                'type' => 'khipu_methods_table',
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
            && $this->is_payment_method_available()
            && $this->is_active_in_panel();
    }

    /**
     * El comercio tiene este medio activo en el panel: su fila de la tabla está activa. Sin
     * tabla (Khipu no respondió cuando había que armarla) vale lo de 4.3.x: medio marcado en
     * «Medios de pago a mostrar» y revisado.
     */
    public function is_active_in_panel()
    {
        $table = $this->methods_table();
        if (null !== $table) {
            $row = WC_Khipu_Methods_Table::find_row($table, static::METHOD_ID);
            return null !== $row && $row['active'];
        }
        return $this->is_method_selected() && $this->is_method_reviewed();
    }

    // ------------------------------------------------------------------
    // Tabla de medios de pago (ver WC_Khipu_Methods_Table)
    // ------------------------------------------------------------------

    /** Clave de la tabla dentro de la opción compartida. */
    const TABLE_KEY = 'methods_table';

    /**
     * Medios que tienen pasarela en este plugin. Uno que no está acá se ve en la tabla,
     * deshabilitado.
     *
     * @return string[]
     */
    public static function supported_method_ids()
    {
        return array(
            WC_Gateway_khipu_simplified_transfer::METHOD_ID,
            WC_Gateway_khipu_regular_transfer::METHOD_ID,
            WC_Gateway_khipu_ligopay::METHOD_ID,
            WC_Gateway_khipu_nave::METHOD_ID,
        );
    }

    /**
     * Ajustes guardados, leídos de nuevo: cada pasarela tiene su copia y otra pudo guardar la
     * tabla en este mismo request.
     *
     * @return array
     */
    private function fresh_settings()
    {
        $settings = get_option($this->get_option_key(), array());
        return is_array($settings) ? $settings : array();
    }

    /**
     * La tabla guardada si es del cobrador configurado, sin consultar a Khipu; si no, null.
     *
     * @return array|null
     */
    public function stored_methods_table()
    {
        $settings = $this->fresh_settings();
        $table = isset($settings[self::TABLE_KEY]) ? $settings[self::TABLE_KEY] : null;
        return WC_Khipu_Methods_Table::is_valid($table, $this->receiver_id) ? WC_Khipu_Methods_Table::normalize($table) : null;
    }

    /**
     * La tabla vigente. Si no hay una de este cobrador se arma con la lista de medios de la
     * cuenta (desde los ajustes de 4.3.x si nunca hubo tabla, o de cero si cambió el Id de
     * cobrador) y se guarda. null sin credenciales o si Khipu no responde: entonces se usa la
     * lógica de 4.3.x.
     *
     * @return array|null
     */
    public function methods_table()
    {
        $table = $this->stored_methods_table();
        if (null !== $table || !$this->is_configured()) {
            return $table;
        }
        $ids = $this->account_method_ids();
        if (empty($ids)) {
            return null;
        }
        $table = $this->merged_methods_table($ids);
        $this->save_methods_table($table);
        return $table;
    }

    /**
     * La tabla guardada fusionada con la lista de medios de la cuenta, sin guardar.
     *
     * @param string[] $account_ids
     * @return array
     */
    public function merged_methods_table(array $account_ids)
    {
        $settings = $this->fresh_settings();
        $now = gmdate('c');
        $legacy_embedded = isset($settings['embedded']) ? $settings['embedded'] : null;
        $saved = isset($settings[self::TABLE_KEY]) ? $settings[self::TABLE_KEY] : null;
        if (!is_array($saved)) {
            // Nunca hubo tabla: tienda que actualiza desde 4.3.x (o instalación nueva).
            return WC_Khipu_Methods_Table::from_legacy(
                $this->receiver_id, $account_ids, self::supported_method_ids(),
                array(
                    'title' => isset($settings['title']) ? $settings['title'] : null,
                    'description' => isset($settings['description']) ? $settings['description'] : null,
                    'embedded' => $legacy_embedded,
                    'enabled_methods' => isset($settings['enabled_methods']) ? $settings['enabled_methods'] : '',
                ),
                $this->reviewed_record(),
                $now
            );
        }
        return WC_Khipu_Methods_Table::merge($saved, $this->receiver_id, $account_ids, self::supported_method_ids(), $legacy_embedded, $now);
    }

    /**
     * Guarda la tabla en la opción compartida sin tocar el resto de los ajustes.
     *
     * @param array $table
     */
    protected function save_methods_table(array $table)
    {
        $settings = $this->fresh_settings();
        $settings[self::TABLE_KEY] = $table;
        update_option($this->get_option_key(), $settings);
        $this->settings[self::TABLE_KEY] = $table;
    }

    /**
     * Fusiona y guarda la tabla con la lista de medios que hay ahora (tras guardar el panel).
     * null si Khipu no entregó la lista: la tabla queda como estaba.
     *
     * @return array|null
     */
    protected function sync_methods_table()
    {
        $ids = $this->account_method_ids();
        if (empty($ids)) {
            return null;
        }
        $table = $this->merged_methods_table($ids);
        $this->save_methods_table($table);
        return $table;
    }

    /** Descripción de 4.3.x (sin tabla). */
    private function legacy_description()
    {
        return isset($this->settings['description']) && is_string($this->settings['description'])
            ? $this->settings['description']
            : WC_Khipu_Methods_Table::DEFAULT_DESCRIPTION;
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
        if (!$this->is_active_in_panel()) {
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
            'subject'           => WC_Khipu_Methods::fit_text('Orden ' . $order->get_order_number() . ' - ' . get_bloginfo('name'), self::PAYMENT_SUBJECT_MAX_CHARS),
            'currency'          => $order->get_currency(),
            'amount'            => (float) number_format($order->get_total(), absint(get_option('woocommerce_price_num_decimals', 2)), '.', ''),
            'transaction_id'    => ltrim($order->get_order_number(), '#'),
            'custom'            => serialize([$order_id, $order->get_order_key()]),
            'body'              => WC_Khipu_Methods::fit_text('Productos incluidos en la compra:' . $cartProductsKhipu, self::PAYMENT_BODY_MAX_CHARS),
            'return_url'        => $this->get_return_url($order),
            'cancel_url'        => self::cancel_return_url($order),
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
            // El comprador ve un texto fijo; el detalle de Khipu (por ejemplo, una moneda que la
            // cuenta no admite) queda en una nota privada del pedido para el comercio.
            /* translators: 1: código HTTP, 2: detalle del error que devolvió Khipu */
            $order->add_order_note(sprintf(__('Khipu: no se pudo crear el cobro (HTTP %1$d). %2$s', 'woocommerce-khipu-gateway'), $http_code, self::create_error_detail($createPaymentResponse)));
            return "<div class='woocommerce-error'>" . esc_html__('No se pudo crear el pago con Khipu. Intenta de nuevo o elige otro medio de pago.', 'woocommerce-khipu-gateway') . '</div>';
        }

        return $createPaymentResponse;
    }

    /**
     * Detalle legible de un error de Khipu al crear el cobro, para la nota del pedido:
     * los «campo: mensaje» de `errors`, o `message` / `error`, o «Khipu no entregó detalle».
     *
     * @param mixed $body respuesta decodificada (o null)
     * @return string
     */
    private static function create_error_detail($body)
    {
        $parts = array();
        if (is_object($body) && isset($body->errors) && is_array($body->errors)) {
            foreach ($body->errors as $item) {
                if (is_object($item) && isset($item->message) && is_scalar($item->message)) {
                    $field = isset($item->field) && is_scalar($item->field) ? (string) $item->field . ': ' : '';
                    $parts[] = $field . (string) $item->message;
                }
            }
        }
        foreach (array('message', 'error') as $prop) {
            if (empty($parts) && is_object($body) && isset($body->$prop) && is_scalar($body->$prop)) {
                $parts[] = (string) $body->$prop;
            }
        }
        if (empty($parts)) {
            return __('Khipu no entregó detalle.', 'woocommerce-khipu-gateway');
        }
        $detail = sanitize_text_field(implode('; ', $parts));
        return function_exists('mb_substr') ? mb_substr($detail, 0, 500) : substr($detail, 0, 500);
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

        list($code, $message) = $this->process_notification($signature, $raw_post);
        WC_Khipu_Credentials::send_status($code);
        exit($message);
    }

    /**
     * Verifica la firma de una notificación y, si es válida, la aplica al pedido.
     *
     * @param string $signature cabecera X-Khipu-Signature
     * @param string $raw_post  cuerpo tal como llegó
     * @return array{0:int,1:string} [código HTTP, respuesta]
     */
    public function process_notification($signature, $raw_post)
    {
        $signature = (string) $signature;
        $raw_post = (string) $raw_post;
        if ('' === (string) $this->secret) {
            return array(401, 'Not configured');
        }
        $parts = WC_Khipu_Credentials::signature_parts($signature);
        $hmac_base64 = base64_encode(hash_hmac('sha256', $parts['t'] . '.' . $raw_post, $this->secret, true));

        if ('' === $parts['s'] || !hash_equals($hmac_base64, $parts['s'])) {
            // Para el aviso de la Llave solo cuenta la notificación de un pago hecho en la tienda.
            if (WC_Khipu_Credentials::is_well_formed_signature($parts['t'], $parts['s'])
                && WC_Khipu_Credentials::can_count_signature_mismatch()
                && $this->is_notification_of_paid_payment($raw_post)
            ) {
                WC_Khipu_Credentials::record_signature_mismatch();
            }
            return array(401, 'Invalid signature');
        }
        WC_Khipu_Credentials::record_signature_match();

        try {
            return $this->apply_verified_notification($raw_post);
        } catch (Throwable $e) {
            // Khipu reintenta la notificación cuando la respuesta no es 2xx.
            if (function_exists('wc_get_logger')) {
                wc_get_logger()->error(
                    sprintf('Khipu webhook: error al procesar la notificación (%s en %s:%d); se respondió 500 para que Khipu la reintente.', get_class($e), basename($e->getFile()), $e->getLine()),
                    array('source' => 'khipu')
                );
            }
            return array(500, 'Could not process notification');
        }
    }

    /**
     * ¿Es la notificación de un pago hecho en la tienda? Tiene que nombrar un pedido de Khipu
     * con su mismo cobro guardado, y Khipu tiene que confirmar, con la API key de la tienda,
     * que ese cobro está pagado y es de ese pedido. No modifica el pedido. Ante la duda, no.
     *
     * @param string $raw_post
     * @return bool
     */
    private function is_notification_of_paid_payment($raw_post)
    {
        try {
            $data = json_decode($raw_post);
            if (!is_object($data) || !isset($data->payment_id) || !is_string($data->payment_id)
                || !preg_match('/^[A-Za-z0-9_-]{1,64}$/', $data->payment_id)
            ) {
                return false;
            }
            // `custom` se lee con una expresión estricta.
            if (!isset($data->custom) || !is_string($data->custom)
                || !preg_match('/^a:2:\{i:0;i:([1-9][0-9]{0,17});i:1;s:[0-9]{1,3}:"([A-Za-z0-9_]{1,64})";\}$/', $data->custom, $m)
            ) {
                return false;
            }
            $order = wc_get_order((int) $m[1]);
            if (!($order instanceof WC_Order) || !hash_equals((string) $order->get_order_key(), $m[2])
                || !in_array($order->get_payment_method(), self::GATEWAY_IDS, true)
            ) {
                return false;
            }
            $stored = (string) $order->get_meta(self::META_PAYMENT_ID);
            if ('' === $stored || !hash_equals($stored, $data->payment_id)) {
                return false;
            }
            // Un pedido que ya está pagado no dice nada de la Llave.
            if ($order->is_paid() || '' !== (string) $order->get_transaction_id()) {
                return false;
            }
            // La consulta a Khipu tiene su propio límite: se anota antes de hacerla.
            if (!WC_Khipu_Credentials::claim_signature_lookup()) {
                return false;
            }
            $response = wp_remote_get('https://payment-api.khipu.com/v3/payments/' . rawurlencode($data->payment_id), array(
                'headers' => self::build_api_headers($this->api_key),
                'timeout' => 10,
            ));
            if (is_wp_error($response) || 200 !== (int) wp_remote_retrieve_response_code($response)) {
                return false;
            }
            $payment = json_decode(wp_remote_retrieve_body($response));
            return is_object($payment)
                && isset($payment->status, $payment->transaction_id)
                && 'done' === $payment->status
                && is_scalar($payment->transaction_id)
                && (string) $payment->transaction_id === ltrim((string) $order->get_order_number(), '#');
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * Aplica al pedido una notificación cuya firma ya se verificó.
     *
     * @param string $raw_post
     * @return array{0:int,1:string} [código HTTP, respuesta]
     */
    private function apply_verified_notification($raw_post)
    {
        $paymentResponse = json_decode($raw_post);
        if (!$paymentResponse) {
            return array(401, 'No payment response for payment ID');
        }

        $order = $this->get_order($paymentResponse);
        if (false === $order) {
            return array(401, 'No order for payment response');
        }
        if (!$order) {
            // Un pedido que no existe (borrado, o aviso de otra tienda) tampoco existirá en
            // el reintento: se responde 200 para que Khipu no insista, y queda en el log.
            if (function_exists('wc_get_logger')) {
                wc_get_logger()->warning(sprintf('Khipu webhook: no order for notification (payment_id %s)', isset($paymentResponse->payment_id) && is_scalar($paymentResponse->payment_id) ? sanitize_text_field((string) $paymentResponse->payment_id) : '?'), array('source' => 'khipu'));
            }
            return array(200, 'No order for payment response');
        }

        if (!in_array($order->get_payment_method(), self::GATEWAY_IDS, true)) {
            return array(401, 'Order is not a Khipu order');
        }

        // Monto o moneda que no calzan con el pedido: 400 (el 401 queda para la firma).
        $expected = self::expected_amount($order);
        $posted_amount = isset($paymentResponse->amount) ? $paymentResponse->amount : null;
        if (!self::amount_matches($posted_amount, $order)) {
            return array(400, 'Wrong amount. Expected: ' . esc_html((string) $expected) . ' got ' . esc_html(is_scalar($posted_amount) ? (string) $posted_amount : gettype($posted_amount)));
        }
        $payment_id = isset($paymentResponse->payment_id) && is_scalar($paymentResponse->payment_id) ? (string) $paymentResponse->payment_id : '';
        $currency = isset($paymentResponse->currency) && is_string($paymentResponse->currency) ? trim($paymentResponse->currency) : '';
        $other_check = null;
        if ('' === $currency) {
            // El aviso no trae la moneda: se le pregunta a Khipu por el cobro (estado, pedido,
            // monto y moneda) en vez de rechazarlo.
            $other_check = $this->check_other_payment($order, $payment_id);
            if ('accept' !== $other_check[0]) {
                if (function_exists('wc_get_logger')) {
                    wc_get_logger()->warning(sprintf('Khipu webhook: order %d, notification without currency and payment %s was not confirmed: %s', $order->get_id(), '' === $payment_id ? '?' : sanitize_text_field($payment_id), $other_check[1]), array('source' => 'khipu'));
                }
                return 'retry' === $other_check[0] ? array(503, 'Payment could not be verified, retry later') : array(400, 'Payment does not match order');
            }
            $currency = (string) $order->get_currency();
        } elseif (!self::currency_matches($currency, $order)) {
            return array(400, 'Wrong currency. Expected: ' . esc_html((string) $order->get_currency()));
        }

        // Un pedido a la vez: dos avisos simultáneos (Khipu reintenta) no deben completar el
        // pago dos veces. El candado vive en MySQL y se suelta al terminar la petición.
        // Un cobro distinto del guardado se consulta a Khipu antes de tomar el candado, para no
        // hacer esperar a la cancelación del modal ni a otro aviso mientras Khipu responde.
        if (null === $other_check && ('' === $payment_id || $payment_id !== (string) $order->get_meta(self::META_PAYMENT_ID))) {
            $other_check = $this->check_other_payment($order, $payment_id);
        }
        global $wpdb;
        $lock_name = self::lock_name('order', $order->get_id());
        $locked = '1' === (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock_name));
        if (!$locked) {
            return array(503, 'Order busy, retry later');
        }
        try {
            $order = $this->reload_order($order->get_id());
            if (!$order) {
                return array(200, 'No order for payment response');
            }
            list($code, $message, $stale_id) = $this->apply_notification($order, $payment_id, $other_check, $currency);
        } finally {
            $this->release_order_lock($lock_name);
        }
        // El último cobro creado quedó sin usar (se pagó con uno anterior): se borra en segundo
        // plano, para no hacer esperar a Khipu (sin Action Scheduler, en el momento).
        if ('' !== $stale_id) {
            self::schedule_stale_discard($order->get_id(), $stale_id, $payment_id);
        }
        return array($code, $message);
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

    /**
     * @param mixed    $currency moneda que trae Khipu
     * @param WC_Order $order
     * @return bool
     */
    private static function currency_matches($currency, $order)
    {
        $expected = strtoupper(trim((string) $order->get_currency()));
        return is_string($currency) && '' !== $expected && strtoupper(trim($currency)) === $expected;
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
        if (!self::currency_matches(isset($payment->currency) ? $payment->currency : null, $order)) {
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
     * Nombre del candado de un pedido. Los candados de MySQL son de todo el servidor: el
     * nombre lleva la base y el prefijo de tablas para que dos tiendas (o dos sitios de una
     * red) no compartan el candado de pedidos con el mismo número.
     *
     * @param string $kind     'order' (cambios de estado del pedido) o 'create' (creación del cobro)
     * @param int    $order_id
     * @return string
     */
    public static function lock_name($kind, $order_id)
    {
        global $wpdb;
        $scope = (defined('DB_NAME') ? DB_NAME : '') . '|' . (isset($wpdb->prefix) ? $wpdb->prefix : '');
        return 'khipu_' . substr(md5($scope), 0, 12) . '_' . $kind . '_' . (int) $order_id;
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
            .woocommerce table.form-table input.khipu-toggle { -webkit-appearance: none; appearance: none; position: relative; box-sizing: border-box; width: 180px; height: 34px; margin: 0; padding: 0; border: 0; border-radius: 17px; background: #e2e2e2; box-shadow: none; vertical-align: middle; cursor: pointer; font: 600 13px/34px sans-serif; }
            .woocommerce table.form-table input.khipu-toggle::before { content: "Redirección"; position: absolute; top: 3px; left: 3px; width: 86px; height: 28px; margin: 0; border-radius: 14px; background: #8347AD; color: #fff; text-align: center; font: 600 13px/28px sans-serif; transform: translateX(88px); transition: transform .2s; }
            .woocommerce table.form-table input.khipu-toggle::after { content: "Embebido"; position: absolute; top: 0; left: 0; width: 90px; height: 34px; color: #666; text-align: center; font: 600 13px/34px sans-serif; }
            .woocommerce table.form-table input.khipu-toggle:checked::before { content: "Embebido"; transform: translateX(0); }
            .woocommerce table.form-table input.khipu-toggle:checked::after { content: "Redirección"; left: auto; right: 0; }
            .woocommerce table.form-table input.khipu-toggle:disabled { opacity: .55; cursor: not-allowed; }
            .woocommerce table.form-table input.khipu-toggle:focus { outline: 2px solid #3CB4E5; outline-offset: 2px; box-shadow: none; }
            .woocommerce table.form-table table.khipu-methods-table { min-width: 760px; }
            .woocommerce table.form-table table.khipu-methods-table th,
            .woocommerce table.form-table table.khipu-methods-table td { display: table-cell; width: auto; padding: 12px; vertical-align: middle; text-align: left; }
        </style>';
        parent::admin_options();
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
        $previous_receiver = (string) $this->receiver_id;
        $saved = parent::process_admin_options();
        // El mismo request dibuja el panel de nuevo: se refrescan las credenciales del objeto.
        $this->init_settings();
        $this->receiver_id = $this->get_option('receiver_id');
        $this->secret = $this->get_option('secret');
        $this->api_key = $this->get_option('api_key');
        $account_changed = $this->discard_selection_if_account_changed($previous_receiver);
        // La lista de medios se cachea 30 s sin distinguir credenciales: al
        // guardar el panel se descarta para que la tabla refleje la cuenta nueva.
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
        // Medios que Khipu sumó o quitó desde que se dibujó el panel, o la tabla de la cuenta
        // nueva si cambió el Id de cobrador.
        $table = $this->sync_methods_table();
        if ($account_changed && class_exists('WC_Admin_Settings')) {
            WC_Admin_Settings::add_message(null !== $table
                ? __('Cambiaste el Id de cobrador: la tabla de medios de pago se armó de nuevo con los medios de la cuenta nueva, todos activos y con sus nombres por defecto. Revísala y guarda si quieres cambiar algo.', 'woocommerce-khipu-gateway')
                : __('Cambiaste el Id de cobrador, pero no se pudieron consultar los medios de pago de la cuenta nueva. Mientras tanto se ofrecen todos sus medios. Vuelve a guardar en unos minutos para armar la tabla.', 'woocommerce-khipu-gateway'));
        }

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
     * Lo guardado para una cuenta de cobro no vale para otra. Si el Id de cobrador cambió, se
     * descarta la selección de 4.3.x («Medios de pago a mostrar»), que es el respaldo cuando no
     * hay tabla: la cuenta nueva parte con todos sus medios. La tabla de la cuenta anterior
     * deja de valer sola (WC_Khipu_Methods_Table::is_valid()). Cambiar solo la API key es la
     * misma cuenta: no se descarta nada.
     *
     * @param string $previous_receiver Id de cobrador antes de guardar
     * @return bool si cambió el Id de cobrador
     */
    protected function discard_selection_if_account_changed($previous_receiver)
    {
        $previous = trim((string) $previous_receiver);
        $current = trim((string) $this->receiver_id);
        if ('' === $previous || '' === $current || $previous === $current) {
            return false;
        }
        if (is_array($this->get_option('enabled_methods'))) {
            $this->update_option('enabled_methods', '');
        }
        return true;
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
        $check = null;
        // Al guardar el panel la marca es inmediata: quien guarda ve el aviso y puede corregir.
        if ($this->confirm_api_key_rejection($response, '/v3/merchants/{id}/paymentMethods', $check, true)) {
            if (class_exists('WC_Admin_Settings')) {
                WC_Admin_Settings::add_error(__('La API de Khipu rechazó la API key. Revisa que sea una API key vigente de tu cuenta de Khipu: mientras tanto, Khipu no aparece en el checkout.', 'woocommerce-khipu-gateway'));
            }
            return;
        }
        if (null !== $check) {
            // La consulta de confirmación no fue un rechazo: vale su respuesta.
            $response = $check;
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
     * Una respuesta que rechaza la API key no la marca sola: se repite una consulta de medios
     * y, si la acepta o no se puede hacer, no hay marca y la respuesta original sigue su
     * manejo de error habitual. Si esa consulta también la rechaza, al guardar el panel
     * ($immediate) la marca queda en el momento; en el resto de los casos el rechazo se anota
     * y la marca queda con otro rechazo al menos un minuto después (ver
     * WC_Khipu_Credentials::note_rejection()). Con las credenciales ya marcadas no se consulta
     * de nuevo.
     *
     * @param array|WP_Error      $response  respuesta de la llamada original
     * @param string              $endpoint  ruta de la llamada original (para el aviso y el log)
     * @param array|WP_Error|null $check     respuesta de la consulta de confirmación, si se hizo
     * @param bool                $immediate true al guardar el panel
     * @return bool true si la API key quedó marcada como rechazada
     */
    private function confirm_api_key_rejection($response, $endpoint, &$check = null, $immediate = false)
    {
        $check = null;
        if (!WC_Khipu_Credentials::response_rejects_api_key($response)) {
            return false;
        }
        if (!WC_Khipu_Credentials::is_api_key_rejected()) {
            $check = wp_remote_get($this->payment_methods_url(), array(
                'headers' => self::build_api_headers($this->api_key),
                'timeout' => 10,
            ));
            if (!WC_Khipu_Credentials::response_rejects_api_key($check)) {
                if (function_exists('wc_get_logger')) {
                    wc_get_logger()->warning(sprintf('Khipu: la API respondió HTTP %d en %s, pero la consulta de confirmación no fue un rechazo de la API key; Khipu se sigue ofreciendo.', (int) wp_remote_retrieve_response_code($response), $endpoint), array('source' => 'khipu'));
                }
                if (null !== self::decode_payment_methods($check)) {
                    // La API aceptó la API key: un primer rechazo anotado deja de contar.
                    WC_Khipu_Credentials::clear_pending_rejection();
                }
                return false;
            }
        }
        if ($immediate) {
            return WC_Khipu_Credentials::check_response($response, $endpoint, $this->receiver_id, $this->api_key);
        }
        return WC_Khipu_Credentials::note_rejection(
            (int) wp_remote_retrieve_response_code($response),
            $endpoint,
            WC_Khipu_Credentials::fingerprint($this->receiver_id, $this->api_key)
        );
    }

    /**
     * Acción en segundo plano (WC_Khipu_Credentials::RECHECK_ACTION): vuelve a probar la API
     * key con una consulta de medios, cuando está marcada como rechazada o cuando hay un
     * primer rechazo anotado. Si la API la acepta, Khipu vuelve a ofrecerse (o se sigue
     * ofreciendo) y lo anotado se borra. Si la rechaza, un primer rechazo de hace al menos un
     * minuto pasa a ser la marca. Una API key marcada se prueba cada 5 minutos durante la
     * primera hora y después cada hora.
     */
    public static function run_api_key_recheck()
    {
        $rejection = WC_Khipu_Credentials::api_key_rejection();
        $pending = null === $rejection ? WC_Khipu_Credentials::pending_rejection() : null;
        if (null === $rejection && null === $pending) {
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
        if (WC_Khipu_Credentials::response_rejects_api_key($response)) {
            // Con la marca se renueva; con un primer rechazo anotado, queda la marca si ya pasó el minuto.
            WC_Khipu_Credentials::note_rejection(
                (int) wp_remote_retrieve_response_code($response),
                '/v3/merchants/{id}/paymentMethods',
                WC_Khipu_Credentials::fingerprint($receiver_id, $api_key)
            );
        } else {
            $methods = self::decode_payment_methods($response);
            if (null !== $methods) {
                WC_Khipu_Credentials::clear_api_key_rejection();
                update_option('woocommerce_gateway_khipu_payment_methods', array('methods' => $methods, 'ts' => time()));
                return;
            }
        }
        // Rechazo o error pasajero: la próxima prueba queda agendada (no se agenda otra si ya hay una).
        $rejection = WC_Khipu_Credentials::api_key_rejection();
        if (null !== $rejection) {
            WC_Khipu_Credentials::schedule_recheck(WC_Khipu_Credentials::recheck_delay(isset($rejection['ts']) ? (int) $rejection['ts'] : 0));
        } elseif (null !== WC_Khipu_Credentials::pending_rejection()) {
            WC_Khipu_Credentials::schedule_recheck(WC_Khipu_Credentials::PENDING_MIN_INTERVAL);
        }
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
        // run_api_key_recheck() (cada 5 minutos la primera hora y después cada hora), y el panel al guardar.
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

            $check = null;
            if ($this->confirm_api_key_rejection($http_response, '/v3/merchants/{id}/paymentMethods', $check)) {
                delete_option('woocommerce_gateway_khipu_payment_methods');
                return null;
            }
            if (null !== $check && !is_wp_error($check)) {
                // Sin marca, vale la respuesta de la consulta de confirmación.
                $http_response = $check;
            }

            $methods = self::decode_payment_methods($http_response);
            if (null !== $methods) {
                // La API aceptó la API key: un primer rechazo anotado deja de contar.
                WC_Khipu_Credentials::clear_pending_rejection();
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
                // Con un primer rechazo de la API key anotado, la consulta siguiente no espera más
                // que el tiempo que debe pasar entre ese rechazo y el que deja la marca.
                $max_wait = null !== WC_Khipu_Credentials::pending_rejection() ? WC_Khipu_Credentials::PENDING_MIN_INTERVAL : self::PAYMENT_METHODS_MAX_WAIT;
                $this->cache_payment_methods_failure($last_good, $failed_wait, $max_wait);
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
     * @param int        $max_wait      tope de la espera
     */
    private function cache_payment_methods_failure($last_good = null, $previous_wait = 0, $max_wait = self::PAYMENT_METHODS_MAX_WAIT)
    {
        $wait = min((int) $max_wait, $previous_wait > 0 ? $previous_wait * 2 : 30);
        update_option('woocommerce_gateway_khipu_payment_methods', array('methods' => $last_good, 'ts' => time(), 'wait' => $wait));
    }

    function get_payment_method_icon($id)
    {
        return self::icon_url($id, get_woocommerce_currency());
    }

    /**
     * URL del ícono de un medio para la moneda de la tienda ('' si no tiene). Ver
     * WC_Khipu_Methods::icon_file().
     *
     * @param string $method_id
     * @param string $currency
     * @return string
     */
    public static function icon_url($method_id, $currency)
    {
        $file = WC_Khipu_Methods::icon_file($method_id, $currency);
        return '' !== $file ? plugins_url('assets/img/' . $file, WC_KHIPU_PLUGIN_FILE) : '';
    }

    /** Alto de los íconos en el checkout: escritorio y pantallas angostas. */
    const ICON_HEIGHT = 36;
    const ICON_HEIGHT_MOBILE = 28;
    /** Ancho de pantalla bajo el cual se usa el alto de pantallas angostas. */
    const ICON_MOBILE_BREAKPOINT = 576;
    /** Alto de los íconos en la tabla del panel. */
    const ICON_HEIGHT_ADMIN = 24;

    /**
     * Ícono del checkout clásico con el alto del diseño, para que no dependa del tema.
     */
    public function get_icon()
    {
        $icon = '';
        if ($this->icon) {
            $icon = '<img src="' . esc_url(WC_HTTPS::force_https_url($this->icon)) . '" alt="' . esc_attr($this->get_title())
                . '" class="khipu-method-icon" style="height:' . (int) self::ICON_HEIGHT . 'px;width:auto;max-height:none" />';
        }
        return apply_filters('woocommerce_gateway_icon', $icon, $this->id);
    }

    /**
     * Estilos de las filas de Khipu en el checkout (clásico y de bloques): el ícono va a la
     * derecha del nombre y en su misma línea; si no caben, se parte el nombre. No toca las
     * filas de otros medios de pago.
     *
     * @return string
     */
    public static function checkout_icon_css()
    {
        $icon = '.khipu-method-icon';
        return 'li[class*="payment_method_khipu"] > label{display:inline-flex;align-items:center;max-width:calc(100% - 2.5em);vertical-align:middle}'
            . '.khipu-method-label{display:inline-flex;align-items:center;min-width:0;max-width:100%}'
            . '.khipu-method-label > span{min-width:0}'
            . 'li[class*="payment_method_khipu"] > label > ' . $icon . ',.khipu-method-label > ' . $icon
            . '{flex:0 0 auto;float:none;height:' . (int) self::ICON_HEIGHT . 'px !important;width:auto !important;max-width:none !important;max-height:none !important;margin:0 0 0 8px !important}'
            . '@media (max-width:' . ((int) self::ICON_MOBILE_BREAKPOINT - 1) . 'px){'
            . 'li[class*="payment_method_khipu"] > label > ' . $icon . ',.khipu-method-label > ' . $icon
            . '{height:' . (int) self::ICON_HEIGHT_MOBILE . 'px !important}}';
    }

    /** Carga los estilos de las filas de Khipu en el checkout y en la página de pago del pedido. */
    public static function enqueue_checkout_styles()
    {
        if (!function_exists('is_checkout') || !is_checkout()) {
            return;
        }
        wp_register_style('khipu-checkout', false, array(), self::PLUGIN_VERSION);
        wp_enqueue_style('khipu-checkout');
        wp_add_inline_style('khipu-checkout', self::checkout_icon_css());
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
     * Campo «Medios de pago»: la tabla, una fila por medio de la cuenta.
     * La tabla se completa en memoria con la lista de medios (caché de 30 s): un medio que
     * Khipu habilitó aparece «Nuevo, sin habilitar» sin apretar nada. Se guarda al guardar.
     */
    public function generate_khipu_methods_table_html($key, $data)
    {
        $field_key = $this->get_field_key($key);
        $configured = $this->is_configured();
        $ids = $configured ? $this->account_method_ids() : array();
        $table = !empty($ids) ? $this->merged_methods_table($ids) : ($configured ? $this->stored_methods_table() : null);
        $supported = self::supported_method_ids();

        ob_start();
        ?>
        <tr valign="top">
            <td class="forminp" colspan="2" style="display:table-cell;width:auto;padding-left:0">
                <p style="margin-bottom:8px"><strong><?php echo wp_kses_post($data['title']); ?></strong></p>
                <p class="description"><?php esc_html_e('Al guardar los cambios se consultan los medios de pago de tu cuenta Khipu.', 'woocommerce-khipu-gateway'); ?></p>
                <?php if (!$configured) : ?>
                    <p class="description"><?php esc_html_e('Ingresa tus credenciales y guarda los cambios para ver los medios de pago de tu cuenta.', 'woocommerce-khipu-gateway'); ?></p>
                <?php elseif (null === $table) : ?>
                    <p class="description"><?php esc_html_e('No se pudieron consultar los medios de pago de tu cuenta. Guarda los cambios para intentar de nuevo.', 'woocommerce-khipu-gateway'); ?></p>
                <?php else : ?>
                    <input type="hidden" name="<?php echo esc_attr($field_key . '_present'); ?>" value="1" />
                    <?php if (WC_Khipu_Methods_Table::has_new($table)) : ?>
                        <div class="inline notice notice-info"><p><?php esc_html_e('Khipu habilitó medios de pago nuevos en tu cuenta. No se muestran en el checkout hasta que los actives aquí y guardes.', 'woocommerce-khipu-gateway'); ?></p></div>
                    <?php endif; ?>
                    <div style="max-width:1000px;overflow-x:auto">
                    <table class="widefat striped khipu-methods-table" id="khipu-methods-table">
                        <thead>
                            <tr>
                                <th><?php esc_html_e('Medio', 'woocommerce-khipu-gateway'); ?></th>
                                <th><?php esc_html_e('Activo', 'woocommerce-khipu-gateway'); ?></th>
                                <th><?php esc_html_e('Nombre en el checkout', 'woocommerce-khipu-gateway'); ?></th>
                                <th><?php esc_html_e('Descripción', 'woocommerce-khipu-gateway'); ?></th>
                                <th><?php esc_html_e('Embebido', 'woocommerce-khipu-gateway'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($table['methods'] as $row) :
                            $id = $row['id'];
                            $name = $field_key . '[rows][' . $id . ']';
                            $known = in_array($id, $supported, true);
                            // Fila apagada: nombre, descripción y modo bloqueados (no viajan y se conserva lo guardado).
                            $locked = !$row['active']; ?>
                            <tr>
                                <td>
                                    <?php $icon = self::icon_url($id, get_woocommerce_currency()); if ($icon) : ?>
                                        <img src="<?php echo esc_url($icon); ?>" alt="" style="height:<?php echo (int) self::ICON_HEIGHT_ADMIN; ?>px;width:auto;vertical-align:middle;margin-right:6px" />
                                    <?php endif; ?>
                                    <strong><?php echo esc_html(WC_Khipu_Methods::label($id)); ?></strong>
                                    <?php if (!empty($row['new'])) : ?>
                                        <br /><span class="khipu-method-new" style="display:inline-block;margin-top:4px;padding:0 6px;border-radius:3px;background:#8347AD;color:#fff;font-size:11px;line-height:18px"><?php esc_html_e('Nuevo, sin habilitar', 'woocommerce-khipu-gateway'); ?></span>
                                    <?php endif; ?>
                                    <?php if (!empty($row['missing'])) : ?>
                                        <br /><span class="description"><?php esc_html_e('Ya no está en tu cuenta: no se ofrece hasta que Khipu lo vuelva a habilitar.', 'woocommerce-khipu-gateway'); ?></span>
                                    <?php endif; ?>
                                    <?php if (!$known) : ?>
                                        <br /><span class="description"><?php esc_html_e('Esta versión del plugin todavía no ofrece este medio.', 'woocommerce-khipu-gateway'); ?></span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($known) : ?>
                                        <input type="hidden" name="<?php echo esc_attr($name . '[active]'); ?>" value="0" />
                                        <input type="checkbox" class="khipu-row-active" name="<?php echo esc_attr($name . '[active]'); ?>" value="1" <?php checked($row['active']); ?> aria-label="<?php echo esc_attr(sprintf(__('Activar %s', 'woocommerce-khipu-gateway'), WC_Khipu_Methods::label($id))); ?>" />
                                    <?php else : ?>
                                        <input type="checkbox" disabled="disabled" />
                                    <?php endif; ?>
                                </td>
                                <?php if (!$known) : ?>
                                <td><?php echo esc_html($row['title']); ?></td>
                                <td><?php echo esc_html(wp_strip_all_tags($row['description'])); ?></td>
                                <td><?php esc_html_e('Siempre redirige', 'woocommerce-khipu-gateway'); ?></td>
                                <?php else : ?>
                                <td>
                                    <input type="text" class="khipu-row-lock" name="<?php echo esc_attr($name . '[title]'); ?>" value="<?php echo esc_attr($row['title']); ?>" maxlength="<?php echo (int) WC_Khipu_Methods_Table::TITLE_MAX_CHARS; ?>" style="width:100%;min-width:280px" <?php disabled($locked); ?> />
                                </td>
                                <td>
                                    <textarea class="khipu-row-lock" name="<?php echo esc_attr($name . '[description]'); ?>" rows="2" style="width:100%;min-width:180px" <?php disabled($locked); ?>><?php echo esc_textarea($row['description']); ?></textarea>
                                </td>
                                <td>
                                    <?php if (WC_Khipu_Methods_Table::admits_embedded($id)) : ?>
                                        <input type="hidden" class="khipu-row-lock" name="<?php echo esc_attr($name . '[mode]'); ?>" value="<?php echo esc_attr(WC_Khipu_Methods_Table::MODE_REDIRECT); ?>" <?php disabled($locked); ?> />
                                        <input type="checkbox" class="khipu-toggle khipu-row-lock" name="<?php echo esc_attr($name . '[mode]'); ?>" value="<?php echo esc_attr(WC_Khipu_Methods_Table::MODE_EMBEDDED); ?>" <?php checked(WC_Khipu_Methods_Table::MODE_EMBEDDED === $row['mode']); ?> <?php disabled($locked); ?> aria-label="<?php echo esc_attr(sprintf(__('Modo de pago de %s: a la izquierda Embebido, a la derecha Redirección', 'woocommerce-khipu-gateway'), WC_Khipu_Methods::label($id))); ?>" />
                                    <?php else : ?>
                                        <?php esc_html_e('Siempre redirige', 'woocommerce-khipu-gateway'); ?>
                                    <?php endif; ?>
                                </td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    </div>
                    <p class="description"><?php esc_html_e('Embebido abre Khipu dentro de tu tienda, sin salir del checkout. En redirección el comprador paga en el sitio de Khipu. «Transferencia manual» siempre va por redirección.', 'woocommerce-khipu-gateway'); ?></p>
                    <p class="description"><?php
                        $when = strtotime((string) $table['fetched_at']);
                        echo esc_html(sprintf(
                            /* translators: 1: fecha y hora, 2: cantidad de medios */
                            _n('Última consulta a Khipu: %1$s · %2$d medio', 'Última consulta a Khipu: %1$s · %2$d medios', count($table['methods']), 'woocommerce-khipu-gateway'),
                            $when ? wp_date(get_option('date_format') . ' ' . get_option('time_format'), $when) : '-',
                            count($table['methods'])
                        )); ?></p>
                <?php endif; ?>
                <script>
                (function () {
                    var table = document.getElementById('khipu-methods-table');
                    if (table) {
                        table.addEventListener('change', function (e) {
                            if (!e.target.classList || !e.target.classList.contains('khipu-row-active')) { return; }
                            var locks = e.target.closest('tr').querySelectorAll('.khipu-row-lock');
                            for (var i = 0; i < locks.length; i++) { locks[i].disabled = !e.target.checked; }
                        });
                    }
                })();
                </script>
            </td>
        </tr>
        <?php
        return ob_get_clean();
    }

    /**
     * Guarda las ediciones de la tabla (WC_Khipu_Methods_Table::apply_edits()). Si la tabla no
     * se mostró (sin credenciales o Khipu sin responder) o se cambió el Id de cobrador en este
     * mismo guardado (lo que se mostró era de la otra cuenta), se conserva lo guardado; la tabla
     * de la cuenta nueva la arma process_admin_options() después.
     */
    public function validate_khipu_methods_table_field($key, $value)
    {
        $stored = isset($this->settings[$key]) ? $this->settings[$key] : '';
        $field_key = $this->get_field_key($key);
        if (empty($_POST[$field_key . '_present'])) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce valida el nonce antes de process_admin_options().
            return $this->fresh_settings()[$key] ?? $stored;
        }
        // receiver_id va antes en el formulario: $this->settings ya trae el que se está guardando.
        $posted_receiver = isset($this->settings['receiver_id']) ? trim((string) $this->settings['receiver_id']) : '';
        if ($posted_receiver !== trim((string) $this->receiver_id)) {
            return $this->fresh_settings()[$key] ?? $stored;
        }
        $ids = $this->account_method_ids();
        $table = !empty($ids) ? $this->merged_methods_table($ids) : $this->stored_methods_table();
        if (null === $table) {
            return $this->fresh_settings()[$key] ?? $stored;
        }
        $rows = (is_array($value) && isset($value['rows']) && is_array($value['rows'])) ? wp_unslash($value['rows']) : array();
        return WC_Khipu_Methods_Table::apply_edits($table, self::sanitize_table_edits($rows), self::supported_method_ids());
    }

    /**
     * Lo que llegó del formulario para cada fila, saneado: el nombre sin HTML y la descripción
     * con el HTML que WordPress permite en una entrada (como la descripción de 4.3.x).
     *
     * @param array $rows
     * @return array
     */
    private static function sanitize_table_edits(array $rows)
    {
        $clean = array();
        foreach ($rows as $id => $row) {
            if (!is_array($row)) {
                continue;
            }
            $edit = array();
            if (isset($row['active']) && is_scalar($row['active'])) {
                $edit['active'] = (string) $row['active'];
            }
            if (isset($row['title']) && is_scalar($row['title'])) {
                $edit['title'] = sanitize_text_field((string) $row['title']);
            }
            if (isset($row['description']) && is_scalar($row['description'])) {
                $edit['description'] = wp_kses_post((string) $row['description']);
            }
            if (isset($row['mode']) && is_scalar($row['mode'])) {
                $edit['mode'] = sanitize_key((string) $row['mode']);
            }
            $clean[(string) $id] = $edit;
        }
        return $clean;
    }

    /**
     * Nombre de la fila para el checkout de bloques (el mismo del checkout clásico).
     *
     * @param string $gateway_id
     * @return string
     */
    public static function blocks_title($gateway_id)
    {
        $gateways = function_exists('WC') && WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();
        return isset($gateways[$gateway_id]) ? (string) $gateways[$gateway_id]->title : 'Khipu';
    }

    /**
     * Descripción de la fila para el checkout de bloques.
     *
     * @param string $gateway_id
     * @return string
     */
    public static function blocks_description($gateway_id)
    {
        $gateways = function_exists('WC') && WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();
        return isset($gateways[$gateway_id]) ? (string) $gateways[$gateway_id]->description : '';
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
    /** Cobro por el que ya se anotó que el comprador volvió desde Khipu sin que se confirmara el pago. */
    const META_RETURN_NOTED = '_khipu_return_noted';
    /** Cobros pagados avisados con el pedido ya cancelado (para anotar cada uno una sola vez). */
    const META_PAID_WHILE_CANCELLED = '_khipu_paid_while_cancelled';
    /** Cobros pagados avisados con el pedido ya pagado con otro (para anotar cada uno una sola vez). */
    const META_PAID_TWICE = '_khipu_paid_twice';
    const AJAX_CANCEL_ACTION = 'khipu_embedded_cancel';

    /**
     * Pago embebido (columna «Embebido» de la fila en la tabla de medios): solo para los
     * medios que existen en Khipu Web (transferencia simplificada, LigoPay y NAVE). La
     * transferencia manual siempre redirige.
     */
    public function is_embedded()
    {
        if (!WC_Khipu_Methods::opens_in_khipu_web(static::METHOD_ID)) {
            return false;
        }
        $row = WC_Khipu_Methods_Table::find_row($this->methods_table(), static::METHOD_ID);
        if (null === $row) {
            // Sin tabla: el «Modo de pago» global de 4.3.x.
            return 'yes' === $this->get_option('embedded', 'yes');
        }
        // El modal se abre solo si la cuenta todavía tiene un medio de Khipu Web.
        return WC_Khipu_Methods_Table::MODE_EMBEDDED === $row['mode'] && $this->embedded_available();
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
     *  - 'reuse'       Khipu respondió bien y el cobro sigue 'pending' y vigente;
     *  - 'unknown'     no se pudo saber su estado (red caída, 403, 404, 429, 5xx,
     *                  respuesta rara): ante la duda no se toca. El 403 es de la API key
     *                  (falta, es inválida o no se pudo verificar) y un 404 puede venir de
     *                  una ruta o de un proxy: ninguno dice nada del cobro (un cobro que no
     *                  existe responde 400). Al reabrir el pedido se trata como 'reuse'; al
     *                  cancelar, el cobro no se borra y el pedido no se cancela;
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
            return 'unknown';
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        if (400 === $code) {
            return 'foreign';
        }
        if ($code < 200 || $code >= 300) {
            return 'unknown';
        }
        $payment = json_decode(wp_remote_retrieve_body($response));
        if (!is_object($payment) || !isset($payment->status) || !is_string($payment->status)) {
            return 'unknown';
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
        return 'unknown';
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
        return array(self::META_PAYMENT_ID, self::META_PAYMENT_URL, self::META_PAYMENT_OWN_URL, self::META_PAYMENT_TOTAL, self::META_PAYMENT_METHOD, self::META_PAYMENT_RECEIVER, self::META_RETURN_NOTED);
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
        // Dos aperturas a la vez de la página de pago del mismo pedido (dos pestañas o
        // navegadores) crearían dos cobros. Se decide de a una: la segunda espera, relee el
        // pedido y reutiliza el cobro de la primera. Es un candado propio, no el del webhook,
        // para que un aviso de pago no espere a las llamadas a Khipu.
        // GET_LOCK devuelve 0 si se agotó la espera y NULL si la base no pudo darlo: en ese
        // caso se sigue sin candado, como antes, para no dejar a la tienda sin poder cobrar.
        global $wpdb;
        $lock_name = self::lock_name('create', $order->get_id());
        $got = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock_name, self::CREATE_LOCK_WAIT));
        if ('0' === (string) $got && null !== $got) {
            return "<div class='woocommerce-info'>" . esc_html__('Tu pago se está preparando en otra ventana. Espera unos segundos y recarga esta página.', 'woocommerce-khipu-gateway') . '</div>';
        }
        $locked = '1' === (string) $got;
        try {
            $fresh = $locked ? $this->reload_order($order->get_id()) : null;
            return $this->get_or_create_payment_locked($fresh ? $fresh : $order);
        } finally {
            if ($locked) {
                $this->release_order_lock($lock_name);
            }
        }
    }

    /** Segundos que una apertura espera a otra que está creando el cobro del mismo pedido. */
    const CREATE_LOCK_WAIT = 30;

    /** Cuerpo de get_or_create_payment(), bajo su candado. */
    private function get_or_create_payment_locked($order)
    {
        $total = (string) $order->get_total();
        $pid   = $order->get_meta(self::META_PAYMENT_ID);
        $url   = $order->get_meta(self::META_PAYMENT_URL);
        $state = $pid ? $this->stored_payment_state($order, $pid) : 'new';

        if ('in_progress' === $state) {
            return "<div class='woocommerce-info'>" . esc_html__('Tu pago está en verificación. Te avisaremos cuando Khipu lo confirme; no es necesario que pagues de nuevo.', 'woocommerce-khipu-gateway') . '</div>';
        }

        if ($pid && $url && in_array($state, array('reuse', 'unknown'), true)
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
        $result = self::cancel_by_buyer($order);
        if (null === $result) {
            wp_send_json_error(array('message' => 'invalid_gateway'), 400);
        }
        if ($result['ok']) {
            wp_send_json_success(array('redirect' => $result['redirect']));
        }
        wp_send_json_error(array('message' => $result['message'], 'redirect' => $result['redirect']));
    }

    /**
     * El comprador desiste del pago: la cancelación del modal (ajax_cancel()) y la vuelta desde
     * Khipu por el `cancel_url` (handle_cancel_return()). Quien llama ya comprobó que el
     * comprador puede pagar el pedido.
     *
     * Primero se le pregunta a Khipu por el cobro; el DELETE solo no alcanza para decidir:
     * Khipu responde 400 tanto a un cobro de otra cuenta como a uno ya pagado. Pagado o en
     * verificación no se toca; pendiente se borra, y si Khipu no acepta el pedido queda como
     * está; con el estado desconocido no se borra ni se cancela.
     *
     * La transferencia manual se paga fuera de Khipu, en el banco del comprador, y el cobro sigue
     * pendiente hasta que Khipu la recibe. Por eso, al volver desde Khipu ($from_return) con ese
     * medio y el cobro pendiente no se borra ni se cancela: el pedido espera el aviso de pago o
     * su vencimiento.
     *
     * @param WC_Order $order
     * @param bool     $from_return true si el comprador vuelve desde Khipu por el `cancel_url`
     * @return array{ok:bool,message:string,redirect:string}|null null si el pedido no es de Khipu
     */
    public static function cancel_by_buyer($order, $from_return = false)
    {
        $gateways = WC()->payment_gateways()->payment_gateways();
        $gateway  = isset($gateways[$order->get_payment_method()]) ? $gateways[$order->get_payment_method()] : null;
        if (!($gateway instanceof WC_Gateway_khipu_abstract)) {
            return null;
        }
        $cart_redirect = add_query_arg('khipu_cancelled', '1', wc_get_cart_url());
        $done = array('ok' => true, 'message' => '', 'redirect' => $cart_redirect);
        $stay = function ($message) use ($gateway, $order) {
            return array('ok' => false, 'message' => $message, 'redirect' => $gateway->get_return_url($order));
        };

        // Khipu Web puede avisar dos veces del mismo cierre: la segunda llamada responde lo
        // mismo que la primera, sin volver a borrar ni cancelar.
        if ($order->has_status('cancelled')) {
            return $done;
        }
        if (!$order->has_status(array('pending', 'failed'))) {
            // Ya pagado o procesado: no se toca; el comprador va a la página del pedido.
            return $stay('order_not_open');
        }

        $pid = $order->get_meta(self::META_PAYMENT_ID);
        $foreign = false;
        if ($pid) {
            $state = $gateway->stored_payment_state($order, $pid);
            if ('in_progress' === $state) {
                // Pagado o en verificación: no se borra ni se cancela, el webhook decide.
                return $stay('payment_in_progress');
            }
            if ('unknown' === $state) {
                // No se supo el estado del cobro: ante la duda no se toca.
                /* translators: %s: código del cobro de Khipu */
                $order->add_order_note(sprintf(__('Khipu: el comprador desistió del pago, pero no se pudo consultar el cobro %s; no se eliminó y el pedido no se canceló.', 'woocommerce-khipu-gateway'), $pid));
                return $stay('payment_state_unknown');
            }
            $foreign = 'foreign' === $state;
            if ('reuse' === $state && $from_return && 'REGULAR_TRANSFER' === $gateway::METHOD_ID) {
                if ((string) $order->get_meta(self::META_RETURN_NOTED) !== (string) $pid) {
                    $order->update_meta_data(self::META_RETURN_NOTED, (string) $pid);
                    $order->save();
                    /* translators: %s: código del cobro de Khipu */
                    $order->add_order_note(sprintf(__('Khipu: el comprador volvió a la tienda desde la transferencia manual. El cobro %s sigue pendiente; el pedido espera la confirmación del pago.', 'woocommerce-khipu-gateway'), $pid));
                }
                return $stay('transfer_pending');
            }
            if ('reuse' === $state) {
                // Sigue pendiente: se borra, y si Khipu no acepta el pedido queda como está.
                $code = $gateway->delete_payment($pid);
                if (!($code >= 200 && $code < 300)) {
                    $order->add_order_note(sprintf('Khipu: no se pudo borrar el cobro %s (HTTP %d); pedido sin cancelar.', $pid, $code));
                    return $stay('delete_failed');
                }
            }
            // 'new' (borrado o vencido en Khipu) y 'foreign' (no existe o es de otra cuenta): no hay nada que borrar.
        }

        // El pedido se cancela bajo el mismo candado que usa el webhook y releyéndolo: dos
        // avisos simultáneos no lo cancelan dos veces, y un pago que entró mientras tanto
        // no se pisa. La llamada a Khipu queda fuera del candado para no hacer esperar al
        // aviso de pago.
        global $wpdb;
        $lock_name = self::lock_name('order', $order->get_id());
        if ('1' !== (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock_name))) {
            return $stay('order_busy');
        }
        $fresh = $gateway->reload_order($order->get_id());
        if ($fresh) {
            $order = $fresh;
        }
        if ($order->has_status('cancelled')) {
            $gateway->release_order_lock($lock_name);
            return $done;
        }
        if (!$order->has_status(array('pending', 'failed'))) {
            $gateway->release_order_lock($lock_name);
            return $stay('order_not_open');
        }

        foreach (self::payment_meta_keys() as $meta) {
            $order->delete_meta_data($meta);
        }
        $order->save();
        $order->update_status('cancelled', $foreign
            ? sprintf('Khipu: el cliente no completó el pago. El cobro %s no existe en Khipu o es de otra cuenta de cobro; no se eliminó.', $pid)
            : __('Khipu: el cliente no completó el pago; cobro eliminado en Khipu.', 'woocommerce-khipu-gateway'));
        $gateway->release_order_lock($lock_name);

        return $done;
    }

    /** Endpoint `?wc-api=khipu_cancel`: el `cancel_url` de los cobros. */
    const CANCEL_RETURN_API = 'khipu_cancel';

    /**
     * URL a la que Khipu lleva al comprador que desiste («Volver al sitio de origen» en
     * Redirección). Lleva el pedido, su llave y un token propio de esta acción.
     *
     * @param WC_Order $order
     * @return string
     */
    public static function cancel_return_url($order)
    {
        return add_query_arg(array(
            'wc-api'   => self::CANCEL_RETURN_API,
            'order_id' => $order->get_id(),
            'key'      => $order->get_order_key(),
            'token'    => self::cancel_return_token($order),
        ), home_url('/'));
    }

    /** @param WC_Order $order */
    private static function cancel_return_token($order)
    {
        return wp_hash(self::CANCEL_RETURN_API . '|' . $order->get_id() . '|' . $order->get_order_key());
    }

    /**
     * Gancho woocommerce_api_khipu_cancel: el comprador vuelve desde Khipu sin pagar. Se
     * cancela como desde el modal (ver cancel_by_buyer()) y se lo lleva al carrito, que se
     * conserva; si el pedido no se cancela (pagado, en verificación, transferencia manual
     * pendiente, estado desconocido), a la página del pedido. Nunca de vuelta a la página
     * de pago, que lo mandaría otra vez a Khipu.
     */
    public static function handle_cancel_return()
    {
        $order_id = isset($_GET['order_id']) ? absint($_GET['order_id']) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- se valida con la llave y el token.
        $key      = isset($_GET['key']) ? wc_clean(wp_unslash($_GET['key'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $token    = isset($_GET['token']) ? sanitize_text_field(wp_unslash($_GET['token'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $order    = $order_id ? wc_get_order($order_id) : null;

        $target = wc_get_cart_url();
        if ($order instanceof WC_Order
            && hash_equals((string) $order->get_order_key(), (string) $key)
            && hash_equals(self::cancel_return_token($order), (string) $token)
            && self::customer_can_pay($order)
        ) {
            $paid = $order->has_status(array('processing', 'completed'));
            $result = self::cancel_by_buyer($order, true);
            if (null !== $result) {
                $target = $result['redirect'];
                // Pedido cancelado: el carrito se conserva para que el comprador pueda volver a
                // intentarlo. Pedido que sigue en curso (en verificación, a la espera de la
                // transferencia o con el cobro en estado desconocido): el carrito se vacía, para
                // que no vuelva a comprar lo mismo y pague dos veces, pero solo si es el carrito
                // de este pedido. Con el pedido ya pagado el enlace solo lleva a su página.
                if (!$result['ok'] && !$paid && self::cart_is_of_order($order)) {
                    WC()->cart->empty_cart();
                }
            }
        }
        wp_safe_redirect($target);
        exit;
    }

    /**
     * true si el carrito de esta sesión es el que originó el pedido (mismo criterio que usa
     * WooCommerce para vaciarlo después de un pago).
     *
     * @param WC_Order $order
     * @return bool
     */
    private static function cart_is_of_order($order)
    {
        if (!function_exists('WC') || !WC()->cart || WC()->cart->is_empty()) {
            return false;
        }
        return $order->has_cart_hash(WC()->cart->get_cart_hash());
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
