<?php

class WC_Gateway_khipu_blocks_regular_transfer extends \Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType {

    // Debe coincidir EXACTO con $this->id de la opción de pago clásica
    protected $name = 'khipuregulartransfer';

    public function initialize() {
        // Se cargan los ajustes de la opción de pago clásica
        $this->settings = get_option( WC_Gateway_khipu_abstract::SETTINGS_OPTION, [] );
    }

    public function is_active() {
        // Activa si la pasarela clásica está encendida y la cuenta tiene el medio. El rango
        // de montos (en PEN, solo sobre el corte) no se mira acá: si la página cargara bajo
        // el corte, la fila no volvería al subir el total. Lo aplica canMakePayment.
        $gateways = function_exists( 'WC' ) && WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : [];
        return isset( $gateways[ WC_Gateway_khipu_regular_transfer::ID ] ) && $gateways[ WC_Gateway_khipu_regular_transfer::ID ]->is_offered();
    }

    public function get_payment_method_script_handles() {
        // Se registra el JS de Blocks (usa un handle único para este método)
        wp_register_script(
            'khipu-blocks-regular',
            plugins_url( '../assets/js/khipu-blocks-regular.js', __FILE__ ),
            [ 'wc-blocks-registry', 'wc-settings', 'wp-element' ],
            // Versión = fecha del archivo, como LigoPay: un cambio del JS no espera a otra versión del plugin.
            file_exists( dirname( __DIR__ ) . '/assets/js/khipu-blocks-regular.js' ) ? (string) filemtime( dirname( __DIR__ ) . '/assets/js/khipu-blocks-regular.js' ) : WC_Gateway_khipu_abstract::PLUGIN_VERSION,
            true
        );
        return [ 'khipu-blocks-regular' ];
    }

    public function get_payment_method_script_handles_for_admin() {
        return $this->get_payment_method_script_handles();
    }

    public function get_payment_method_data() {
        return [
            'title'       => WC_Khipu_Methods::compose_title( $this->get_setting( 'title', 'Khipu' ), WC_Gateway_khipu_regular_transfer::METHOD_ID ),
            'description' => $this->get_setting( 'description', 'Paga con tu banco' ),
            'icon'        => WC_Gateway_khipu_abstract::blocks_icon( WC_Gateway_khipu_regular_transfer::ID ),
            'supports'    => [ 'products' ],
            // Rango de montos (PEN): el JS oculta la fila fuera de él.
            'amount_range' => WC_Khipu_Methods::blocks_range( WC_Gateway_khipu_regular_transfer::METHOD_ID ),
        ];
    }
}
