<?php
// EU Banks Update 1.5.7 — TortoiseSVN touch (no webhook RSA in this package).

namespace FenaCommerceGateway;

class OrderComplete
{
    public static function title($old)
    {
        global $woocommerce;

        $order_number = self::getOrderNumber();
        $status = self::getOrderStatus();
        $logger = FenaLogger::getInstance();

        $orderId = null;

        $meta_keys = ['_alg_wc_full_custom_order_number', '_order_number'];
        foreach ($meta_keys as $key) {
            $query = new \WP_Query([ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Required for order lookup
                'post_type' => 'shop_order',
                'post_status' => 'any',
                'meta_query' => [
                    [
                        'key' => $key,
                        'value' => $order_number,
                        'compare' => '=',
                    ]
                ],
            ]);
            if (!empty($query->posts)) {
                $orderId = $query->posts[0]->ID;
                break;
            }
        }

        if (!$orderId) {
            $logger->warning('Order ID not found for order number', ['order_number' => $order_number]);
            return $old;
        }

        $order = wc_get_order($orderId);

        if (!$order) {
            $logger->warning('No order found after lookup', ['order_id' => $orderId]);
            return $old;
        }

        if ($order->get_payment_method() !== 'fena_payment') {
            return $old;
        }

        if ($status === 'rejected') {
            // translators: Message shown when payment is rejected on thank you page
            return esc_html__('Your payment has been cancelled.', 'fena-ecommerce-toolkit');
        }

        return $old;
    }

    public static function text($old)
    {
        if (self::checkOrderStatus()) {
            return $old;
        }

        // translators: Message shown below the title if payment was rejected
        return esc_html__('Unfortunately your payment has been rejected.', 'fena-ecommerce-toolkit');
    }

    private static function getOrderStatus()
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        return isset($_GET['status']) ? sanitize_text_field(wp_unslash($_GET['status'])) : 'rejected';
    }

    private static function getOrderNumber()
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        return isset($_GET['order_id']) ? sanitize_text_field(wp_unslash($_GET['order_id'])) : '0';
    }

    private static function checkOrderStatus()
    {
        return self::getOrderStatus() !== 'rejected';
    }
}
