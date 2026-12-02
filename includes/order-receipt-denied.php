<?php
/**
 * Reemplaza checkout/order-receipt.php cuando quien abre la página de pago de un pedido de
 * Khipu no puede pagarlo (ver WC_Gateway_khipu_abstract::filter_receipt_template()).
 * No muestra datos del pedido.
 *
 * @var WC_Order $order
 */
if (!defined('ABSPATH')) {
    exit;
}
echo WC_Gateway_khipu_abstract::denied_receipt_html($order); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escapado al armarlo.
