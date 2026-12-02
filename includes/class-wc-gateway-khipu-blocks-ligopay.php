<?php

class WC_Gateway_khipu_blocks_ligopay extends \Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType {

    // Debe coincidir EXACTO con $this->id de la opción de pago clásica
    protected $name = 'khipuligopay';

    public function initialize() {
        // Ajustes compartidos del panel único de Khipu
        $this->settings = get_option( WC_Gateway_khipu_abstract::SETTINGS_OPTION, [] );
    }

    public function is_active() {
        // Activa si la pasarela clásica está encendida y la cuenta tiene el medio. El rango
        // de montos no se mira acá: si la página cargara fuera del rango, la fila no volvería
        // al cambiar el total. Lo aplica canMakePayment en el navegador.
        $gateways = function_exists( 'WC' ) && WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : [];
        return isset( $gateways[ WC_Gateway_khipu_ligopay::ID ] ) && $gateways[ WC_Gateway_khipu_ligopay::ID ]->is_offered();
    }

    public function get_payment_method_script_handles() {
        $file = dirname( __DIR__ ) . '/assets/js/khipu-blocks-ligopay.js';
        wp_register_script(
            'khipu-blocks-ligopay',
            plugins_url( '../assets/js/khipu-blocks-ligopay.js', __FILE__ ),
            [ 'wc-blocks-registry', 'wc-settings', 'wp-element' ],
            file_exists( $file ) ? (string) filemtime( $file ) : '1.0.0',
            true
        );
        return [ 'khipu-blocks-ligopay' ];
    }

    public function get_payment_method_script_handles_for_admin() {
        return $this->get_payment_method_script_handles();
    }

    public function get_payment_method_data() {
        return [
            'title'       => WC_Khipu_Methods::compose_title( $this->get_setting( 'title', 'Khipu' ), WC_Gateway_khipu_ligopay::METHOD_ID ),
            'description' => $this->get_setting( 'description', 'Paga con tu banco' ),
            'icon'        => WC_Gateway_khipu_abstract::blocks_icon( WC_Gateway_khipu_ligopay::ID ),
            'supports'    => [ 'products' ],
            // Rango de montos (PEN): el JS oculta la fila fuera de él.
            'amount_range' => WC_Khipu_Methods::blocks_range( WC_Gateway_khipu_ligopay::METHOD_ID ),
        ];
    }
}
