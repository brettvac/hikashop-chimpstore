<?php
/**
 * @package     Joomla.Site
 * @subpackage  plg_hikashop_chimpstore
 * @version     1.1
 * @license     GNU General Public License version 2 or later
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\Database\DatabaseInterface;

require_once __DIR__ . '/helper/mailchimphelper.php';

if (!class_exists('hikashopPlugin')) {
    require_once JPATH_ADMINISTRATOR . '/components/com_hikashop/helpers/plugin.php';
}

/**
 * HikaShop to Mailchimp integration.
 */
class plgHikashopChimpstore extends hikashopPlugin
{
    public function __construct(&$subject, $config = [])
    {
        parent::__construct($subject, $config);
        Factory::getApplication()->getLanguage()->load('plg_hikashop_chimpstore', JPATH_ADMINISTRATOR);
    }

    /**
     * Log only when the plugin's Debug option is enabled.
     */
    private function debugLog($message): void
    {
        if (!(bool) $this->params->get('debug', 0)) {
            return;
        }

        if (!defined('DS')) {
            define('DS', DIRECTORY_SEPARATOR);
        }

        $helper = rtrim(JPATH_ADMINISTRATOR, DS)
            . DS . 'components'
            . DS . 'com_hikashop'
            . DS . 'helpers'
            . DS . 'helper.php';

        include_once $helper;

        hikashop_writeToLog('[chimpstore] ' . $message, 'chimpstore');
    }

    private function createMailchimpClient(string $apiKey): ?MailchimpHelper
    {
        try {
            return new MailchimpHelper($apiKey);
        } catch (\Throwable $e) {
            $this->debugLog('Could not initialize Mailchimp client: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * A newly-created order can still be awaiting payment. Only synchronize
     * orders which are already confirmed at creation time (for example,
     * payment-free orders).
     */
    public function onAfterOrderCreate(&$order, &$send_email)
    {
        if (($order->order_status ?? '') !== 'confirmed') {
            $this->debugLog(
                'Order skipped: status is '
                . (string) ($order->order_status ?? 'unknown')
                . ', not confirmed.'
            );
            return;
        }

        $this->syncConfirmedOrder($order);
    }

    /**
     * Synchronize only when an existing order changes to confirmed.
     */
    public function onAfterOrderUpdate(&$order, &$send_email)
    {
        $newStatus = (string) ($order->order_status ?? '');
        $oldStatus = (string) ($order->old->order_status ?? '');

        if ($newStatus !== 'confirmed' || $oldStatus === '' || $oldStatus === 'confirmed') {
            return;
        }

        $orderId = (int) ($order->order_id ?? 0);
        if ($orderId <= 0) {
            $this->debugLog('Order confirmation skipped: order ID is missing.');
            return;
        }

        $orderClass = hikashop_get('class.order');
        $fullOrder = $orderClass
            ? $orderClass->loadFullOrder($orderId, true, false)
            : null;

        if (!$fullOrder) {
            $this->debugLog('Order confirmation skipped: could not load full order ' . $orderId . '.');
            return;
        }

        $fullOrder->order_status = $newStatus;
        $fullOrder->cart = (object) [
            'products' => $fullOrder->products ?? [],
            'billing_address' => $fullOrder->billing_address ?? null,
        ];

        $this->syncConfirmedOrder($fullOrder);
    }

    /**
     * Synchronize one confirmed HikaShop order with Mailchimp.
     */
    private function syncConfirmedOrder($order): void
    {
        if (($order->order_status ?? '') !== 'confirmed') {
            return;
        }

        if (empty($order->cart->products) && !empty($order->products)) {
            $order->cart = (object) [
                'products' => $order->products,
                'billing_address' => $order->billing_address ?? null,
            ];
        }

        if (!$this->params) {
            return;
        }

        $apiKey  = trim((string) $this->params->get('api_key', ''));
        $storeId = trim((string) $this->params->get('store_id', ''));

        if ($apiKey === '' || $storeId === '') {
            return;
        }

        $userClass = hikashop_get('class.user');
        $user = $userClass
            ? $userClass->get((int) ($order->order_user_id ?? 0))
            : null;

        $email = trim((string) ($user->user_email ?? ''));

        if ($email === '') {
            $this->debugLog('Order skipped: customer email address is blank.');
            return;
        }

        if (
            empty($order->cart->products)
            || !is_iterable($order->cart->products)
        ) {
            $this->debugLog('Order skipped: no order products were available.');
            return;
        }

        $mailchimpInstance = $this->createMailchimpClient($apiKey);

        if (!$mailchimpInstance) {
            return;
        }

        $app = Factory::getApplication();

        $campaignId = $app->input->getString('mc_cid', '');

        if ($campaignId === '' && isset($_COOKIE['mc_cid'])) {
            $campaignId = (string) $_COOKIE['mc_cid'];
        }

        $currencyCode = 'USD';
        $currencyId = (int) ($order->order_currency_id ?? 0);

        if ($currencyId > 0) {
            $currencyClass = hikashop_get('class.currency');
            $currency = $currencyClass
                ? $currencyClass->get($currencyId)
                : null;

            if (!empty($currency->currency_code)) {
                $currencyCode = strtoupper(
                    (string) $currency->currency_code
                );
            }
        }

        $lines = [];

        foreach ($order->cart->products as $product) {
            $productId = (string) (
                $product->product_id
                ?? $product->cart_product_id
                ?? ''
            );

            if ($productId === '') {
                continue;
            }

            $lines[] = [
                'id'                 => (string) (
                    $product->cart_product_id ?? $productId
                ),
                'product_id'         => $productId,
                'product_variant_id' => $productId,
                'quantity'           => (int) (
                    $product->order_product_quantity ?? 1
                ),
                'price'              => (float) (
                    $product->order_product_price ?? 0
                ),
            ];
        }

        if (!$lines) {
            $this->debugLog('Order skipped: no valid order lines were available.');
            return;
        }

        $orderId = (string) (
            $order->order_number ?? $order->order_id ?? ''
        );

        $price = (float) ($order->order_full_price ?? 0)
            - (float) ($order->order_discount_price ?? 0)
            - (float) ($order->order_shipping_price ?? 0);

        $billingAddress = $order->cart->billing_address ?? null;

        if (!$billingAddress) {
            $billingAddressId = (int) (
                $order->order_billing_address_id ?? 0
            );

            if ($billingAddressId > 0) {
                $addressClass = hikashop_get('class.address');

                if ($addressClass) {
                    $billingAddress = $addressClass->get(
                        $billingAddressId
                    );
                }
            }
        }

        $firstName = trim((string) (
            $billingAddress->address_firstname ?? ''
        ));

        $lastName = trim((string) (
            $billingAddress->address_lastname ?? ''
        ));

        $customerId = (string) (
            $user->user_id ?? $order->order_user_id ?? ''
        );

        if ($customerId === '') {
            $this->debugLog('Order skipped: customer ID is missing.');
            return;
        }

        $this->debugLog(
            'Customer data: ID=' . $customerId
            . ', billing address ID='
            . (int) ($order->order_billing_address_id ?? 0)
            . ', first name available='
            . ($firstName !== '' ? 'yes' : 'no')
            . ', last name available='
            . ($lastName !== '' ? 'yes' : 'no')
        );

        $customerData = [
            'id'            => $customerId,
            'email_address' => $email,
            'opt_in_status' => false,
        ];

        if ($firstName !== '') {
            $customerData['first_name'] = $firstName;
        }

        if ($lastName !== '') {
            $customerData['last_name'] = $lastName;
        }

        $mailchimpInstance->put(
            "ecommerce/stores/{$storeId}/customers/{$customerId}",
            $customerData
        );

        if (!$mailchimpInstance->success()) {
            $this->debugLog(
                'Customer synchronization failed for '
                . $customerId . ': '
                . (string) $mailchimpInstance->getLastError()
            );

            return;
        }

        $this->debugLog(
            'Customer synchronization succeeded for '
            . $customerId . '.'
        );

        $orderData = [
            'id'            => $orderId,
            'customer'      => [
                'id' => $customerId,
            ],
            'currency_code' => $currencyCode,
            'order_total'   => max(0, $price),
            'lines'         => $lines,
        ];

        if ($campaignId !== '') {
            $orderData['campaign_id'] = $campaignId;
        }

        $mailchimpInstance->post(
            "ecommerce/stores/{$storeId}/orders",
            $orderData
        );

        if (!$mailchimpInstance->success()) {
            $this->debugLog(
                'Mailchimp order sync failed for order '
                . $orderId . ': '
                . (string) $mailchimpInstance->getLastError()
            );
        } else {
            $this->debugLog(
                'Mailchimp order sync succeeded for order '
                . $orderId . '.'
            );
        }
    }
}
