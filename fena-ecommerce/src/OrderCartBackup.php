<?php
// EU Banks Update — cart/order line snapshot to recover wiped Pay-by-Bank orders.

namespace FenaCommerceGateway;

/**
 * Snapshots WooCommerce order lines when a Fena payment is created, and can
 * restore them if products disappear before/after the paid webhook.
 *
 * Meta key: _fena_cart_backup
 */
class OrderCartBackup
{
    public const META_KEY = '_fena_cart_backup';

    /**
     * Capture product / shipping / fee / coupon lines + totals from the live order.
     *
     * @param \WC_Order $order
     * @return array|null Snapshot array, or null if there is nothing useful to store
     */
    public static function capture($order)
    {
        if (!$order || !is_a($order, \WC_Order::class)) {
            return null;
        }

        $items = [];
        foreach ($order->get_items('line_item') as $item) {
            /** @var \WC_Order_Item_Product $item */
            $items[] = [
                'type'         => 'line_item',
                'name'         => (string) $item->get_name(),
                'product_id'   => (int) $item->get_product_id(),
                'variation_id' => (int) $item->get_variation_id(),
                'quantity'     => (float) $item->get_quantity(),
                'subtotal'     => (string) $item->get_subtotal(),
                'total'        => (string) $item->get_total(),
                'subtotal_tax' => (string) $item->get_subtotal_tax(),
                'total_tax'    => (string) $item->get_total_tax(),
                'taxes'        => $item->get_taxes(),
                'meta'         => self::exportItemMeta($item),
            ];
        }

        if (count($items) === 0) {
            return null;
        }

        $shipping = [];
        foreach ($order->get_items('shipping') as $item) {
            /** @var \WC_Order_Item_Shipping $item */
            $shipping[] = [
                'method_title' => (string) $item->get_method_title(),
                'method_id'    => (string) $item->get_method_id(),
                'instance_id'  => (string) $item->get_instance_id(),
                'total'        => (string) $item->get_total(),
                'total_tax'    => (string) $item->get_total_tax(),
                'taxes'        => $item->get_taxes(),
            ];
        }

        $fees = [];
        foreach ($order->get_items('fee') as $item) {
            /** @var \WC_Order_Item_Fee $item */
            $fees[] = [
                'name'      => (string) $item->get_name(),
                'total'     => (string) $item->get_total(),
                'total_tax' => (string) $item->get_total_tax(),
                'taxes'     => $item->get_taxes(),
            ];
        }

        $coupons = [];
        foreach ($order->get_items('coupon') as $item) {
            /** @var \WC_Order_Item_Coupon $item */
            $coupons[] = [
                'code'         => (string) $item->get_code(),
                'discount'     => (string) $item->get_discount(),
                'discount_tax' => (string) $item->get_discount_tax(),
            ];
        }

        return [
            'captured_at'   => gmdate('c'),
            'order_id'      => (int) $order->get_id(),
            'currency'      => (string) $order->get_currency(),
            'item_count'    => count($items),
            'order_total'   => (string) $order->get_total(),
            'order_subtotal'=> (string) $order->get_subtotal(),
            'discount_total'=> (string) $order->get_discount_total(),
            'shipping_total'=> (string) $order->get_shipping_total(),
            'cart_tax'      => (string) $order->get_cart_tax(),
            'shipping_tax'  => (string) $order->get_shipping_tax(),
            'items'         => $items,
            'shipping'      => $shipping,
            'fees'          => $fees,
            'coupons'       => $coupons,
        ];
    }

    /**
     * Persist snapshot onto the order (no-op if capture returns null).
     *
     * @param \WC_Order $order
     */
    public static function store($order)
    {
        $snapshot = self::capture($order);
        if ($snapshot === null) {
            return;
        }

        $order->update_meta_data(self::META_KEY, wp_json_encode($snapshot));
        $order->save_meta_data();

        FenaLogger::getInstance()->debug('Stored Fena cart backup', [
            'order_id'   => $order->get_id(),
            'item_count' => $snapshot['item_count'],
            'total'      => $snapshot['order_total'],
        ]);
    }

    /**
     * @param \WC_Order $order
     * @return array|null
     */
    public static function load($order)
    {
        if (!$order) {
            return null;
        }

        $raw = $order->get_meta(self::META_KEY);
        if ($raw === '' || $raw === null) {
            return null;
        }

        if (is_array($raw)) {
            return $raw;
        }

        $decoded = json_decode((string) $raw, true);
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * True when the live order has lost product lines that exist in the backup.
     *
     * @param \WC_Order $order
     * @param array|null $snapshot
     */
    public static function needsRestore($order, $snapshot = null)
    {
        $snapshot = $snapshot ?: self::load($order);
        if (!$snapshot || empty($snapshot['items']) || !is_array($snapshot['items'])) {
            return false;
        }

        $liveCount = count($order->get_items('line_item'));
        $backupCount = (int) ($snapshot['item_count'] ?? count($snapshot['items']));

        if ($backupCount > 0 && $liveCount === 0) {
            return true;
        }

        // Partial wipe / total collapse while backup still has products.
        $backupTotal = (float) ($snapshot['order_total'] ?? 0);
        $liveTotal   = (float) $order->get_total();
        if ($backupCount > $liveCount && $backupTotal > 0.01 && $liveTotal + 0.01 < $backupTotal * 0.5) {
            return true;
        }

        return false;
    }

    /**
     * Restore wiped lines from backup. Uses stored totals (does not recalculate from catalog).
     *
     * @param \WC_Order $order
     * @return bool True if restore ran
     */
    public static function restoreIfNeeded($order)
    {
        $snapshot = self::load($order);
        if (!self::needsRestore($order, $snapshot)) {
            return false;
        }

        $logger = FenaLogger::getInstance();
        $logger->warning('Order product lines missing — restoring from Fena cart backup', [
            'order_id'        => $order->get_id(),
            'live_item_count' => count($order->get_items('line_item')),
            'backup_items'    => $snapshot['item_count'] ?? 0,
            'live_total'      => $order->get_total(),
            'backup_total'    => $snapshot['order_total'] ?? '',
            'payment_method'  => $order->get_payment_method(),
        ]);

        // Remove residual empty / shipping-only product rows if any, keep structure clean.
        foreach ($order->get_items('line_item') as $item_id => $item) {
            $order->remove_item($item_id);
        }

        foreach ($snapshot['items'] as $row) {
            $item = new \WC_Order_Item_Product();
            $item->set_name((string) ($row['name'] ?? 'Restored item'));
            $item->set_product_id((int) ($row['product_id'] ?? 0));
            $item->set_variation_id((int) ($row['variation_id'] ?? 0));
            $item->set_quantity((float) ($row['quantity'] ?? 1));
            $item->set_subtotal((string) ($row['subtotal'] ?? $row['total'] ?? '0'));
            $item->set_total((string) ($row['total'] ?? '0'));
            if (isset($row['subtotal_tax'])) {
                $item->set_subtotal_tax((string) $row['subtotal_tax']);
            }
            if (isset($row['total_tax'])) {
                $item->set_total_tax((string) $row['total_tax']);
            }
            if (!empty($row['taxes']) && is_array($row['taxes'])) {
                $item->set_taxes($row['taxes']);
            }
            if (!empty($row['meta']) && is_array($row['meta'])) {
                foreach ($row['meta'] as $meta) {
                    if (!empty($meta['key'])) {
                        $item->add_meta_data((string) $meta['key'], $meta['value'] ?? '', false);
                    }
                }
            }
            $order->add_item($item);
        }

        // Restore shipping only if none remain (wipe sometimes leaves shipping).
        if (count($order->get_items('shipping')) === 0 && !empty($snapshot['shipping']) && is_array($snapshot['shipping'])) {
            foreach ($snapshot['shipping'] as $row) {
                $ship = new \WC_Order_Item_Shipping();
                $ship->set_method_title((string) ($row['method_title'] ?? 'Shipping'));
                $ship->set_method_id((string) ($row['method_id'] ?? ''));
                $ship->set_instance_id((string) ($row['instance_id'] ?? ''));
                $ship->set_total((string) ($row['total'] ?? '0'));
                if (isset($row['total_tax'])) {
                    $ship->set_total_tax((string) $row['total_tax']);
                }
                if (!empty($row['taxes']) && is_array($row['taxes'])) {
                    $ship->set_taxes($row['taxes']);
                }
                $order->add_item($ship);
            }
        }

        if (count($order->get_items('fee')) === 0 && !empty($snapshot['fees']) && is_array($snapshot['fees'])) {
            foreach ($snapshot['fees'] as $row) {
                $fee = new \WC_Order_Item_Fee();
                $fee->set_name((string) ($row['name'] ?? 'Fee'));
                $fee->set_total((string) ($row['total'] ?? '0'));
                if (isset($row['total_tax'])) {
                    $fee->set_total_tax((string) $row['total_tax']);
                }
                if (!empty($row['taxes']) && is_array($row['taxes'])) {
                    $fee->set_taxes($row['taxes']);
                }
                $order->add_item($fee);
            }
        }

        if (count($order->get_items('coupon')) === 0 && !empty($snapshot['coupons']) && is_array($snapshot['coupons'])) {
            foreach ($snapshot['coupons'] as $row) {
                $coupon = new \WC_Order_Item_Coupon();
                $coupon->set_code((string) ($row['code'] ?? ''));
                $coupon->set_discount((string) ($row['discount'] ?? '0'));
                $coupon->set_discount_tax((string) ($row['discount_tax'] ?? '0'));
                $order->add_item($coupon);
            }
        }

        // Apply authoritative totals from snapshot (avoid catalog recalculation drift).
        if (isset($snapshot['discount_total'])) {
            $order->set_discount_total((string) $snapshot['discount_total']);
        }
        if (isset($snapshot['shipping_total'])) {
            $order->set_shipping_total((string) $snapshot['shipping_total']);
        }
        if (isset($snapshot['cart_tax'])) {
            $order->set_cart_tax((string) $snapshot['cart_tax']);
        }
        if (isset($snapshot['shipping_tax'])) {
            $order->set_shipping_tax((string) $snapshot['shipping_tax']);
        }
        if (isset($snapshot['order_total'])) {
            $order->set_total((string) $snapshot['order_total']);
        }

        $order->add_order_note(
            sprintf(
                /* translators: 1: item count 2: order total */
                esc_html__('FENA: Restored %1$d product line(s) from cart backup (total %2$s). Items were missing after Pay by Bank.', 'fena-ecommerce-toolkit'),
                (int) ($snapshot['item_count'] ?? count($snapshot['items'])),
                (string) ($snapshot['order_total'] ?? '')
            ),
            0
        );

        $order->save();

        $logger->info('Fena cart backup restore completed', [
            'order_id'   => $order->get_id(),
            'item_count' => count($order->get_items('line_item')),
            'total'      => $order->get_total(),
        ]);

        return true;
    }

    /**
     * @param \WC_Order_Item $item
     * @return array<int, array{key:string,value:mixed}>
     */
    private static function exportItemMeta($item)
    {
        $out = [];
        foreach ($item->get_meta_data() as $meta) {
            $data = $meta->get_data();
            if (empty($data['key']) || str_starts_with((string) $data['key'], '_')) {
                continue;
            }
            $out[] = [
                'key'   => (string) $data['key'],
                'value' => $data['value'] ?? '',
            ];
        }
        return $out;
    }
}
