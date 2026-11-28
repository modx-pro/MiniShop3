<?php

declare(strict_types=1);

namespace MiniShop3\Services\Payment;

use MiniShop3\Controllers\Payment\PaymentProviderInterface;
use MiniShop3\MiniShop3;
use MiniShop3\Model\msDeliveryMember;
use MiniShop3\Model\msOrder;
use MiniShop3\Model\msPayment;
use MODX\Revolution\modX;

/**
 * Service for working with payments
 *
 * Handles business logic related to order payments,
 * including loading controllers, sending to payment gateway,
 * receiving payments and cost calculation
 */
class PaymentService
{
    protected modX $modx;

    protected ?MiniShop3 $ms3 = null;

    protected string $defaultControllerClass = 'MiniShop3\\Controllers\\Payment\\DefaultPayment';

    public function __construct(modX $modx)
    {
        $this->modx = $modx;

        if ($modx->services->has('ms3')) {
            $ms3 = $modx->services->get('ms3');
            $this->ms3 = $ms3 instanceof MiniShop3 ? $ms3 : null;
        }
    }

    /**
     * Load payment controller (payment handler)
     *
     * Creates payment controller instance based on class from settings.
     * If class is not specified, uses default controller (DefaultPayment).
     *
     * @param msPayment $payment
     * @return PaymentProviderInterface|null Payment controller or null on error
     */
    public function loadPaymentHandler(msPayment $payment): ?PaymentProviderInterface
    {
        $class = $payment->get('class');
        if (empty($class)) {
            $class = $this->defaultControllerClass;
        }

        try {
            $controller = new $class($this->ms3, ['payment' => $payment]);

            if (!$controller instanceof PaymentProviderInterface) {
                $this->modx->log(
                    modX::LOG_LEVEL_ERROR,
                    sprintf(
                        'PaymentService: Class "%s" does not implement'
                        . ' PaymentProviderInterface for payment method ID=%d',
                        $class,
                        $payment->get('id')
                    )
                );
                return null;
            }

            return $controller;
        } catch (\Throwable $e) {
            $this->modx->log(
                modX::LOG_LEVEL_ERROR,
                sprintf(
                    'PaymentService: Error loading payment controller "%s": %s',
                    $class,
                    $e->getMessage()
                )
            );
            return null;
        }
    }

    /**
     * Send user to payment gateway
     *
     * Redirects user to payment system website for order payment.
     * Controller can generate auto-submit form or return URL for redirect.
     *
     * @param msPayment $payment Payment method
     * @param PaymentProviderInterface|null $controller Payment controller (if null - will be loaded)
     * @param msOrder $order Order
     * @return array|bool Array with redirect data or false on error
     */
    public function sendToPaymentGateway(
        msPayment $payment,
        ?PaymentProviderInterface $controller,
        msOrder $order
    ) {
        if (!$controller instanceof PaymentProviderInterface) {
            $controller = $this->loadPaymentHandler($payment);
            if (!$controller) {
                return false;
            }
        }

        $response = $controller->send($order);
        if (!empty($response['success'])) {
            try {
                $this->recordAttemptFromSend($payment, $order, $response);
            } catch (\Throwable $exception) {
                $this->modx->log(
                    modX::LOG_LEVEL_ERROR,
                    sprintf(
                        'PaymentService: failed to record payment attempt for order #%s: %s',
                        (string) $order->get('id'),
                        $exception->getMessage()
                    )
                );
                $this->modx->lexicon->load('minishop3:default');

                return [
                    'success' => false,
                    'message' => $this->modx->lexicon('ms3_err_payment_attempt_record'),
                    'data' => is_array($response['data'] ?? null) ? $response['data'] : [],
                ];
            }
        }

        return $response;
    }

    /**
     * Stored open-attempt link, otherwise send() + initiate via sendToPaymentGateway.
     */
    public function resolvePaymentLink(
        msPayment $payment,
        ?PaymentProviderInterface $controller,
        msOrder $order,
    ): ?string {
        $methodId = (int) $payment->get('id') ?: null;
        $stored = $this->storedOpenPaymentLink((int) $order->get('id'), $methodId);
        if ($stored !== null) {
            return $stored;
        }
        $response = $this->sendToPaymentGateway($payment, $controller, $order);
        if (!is_array($response) || empty($response['success'])) {
            return null;
        }
        $link = $response['data']['payment_link'] ?? null;

        return is_string($link) && $link !== '' ? $link : null;
    }

    public function storedOpenPaymentLink(int $orderId, ?int $paymentMethodId = null): ?string
    {
        if ($orderId <= 0 || !$this->modx->services->has('ms3_payment_lifecycle')) {
            return null;
        }
        $lifecycle = $this->modx->services->get('ms3_payment_lifecycle');
        if (!$lifecycle instanceof PaymentLifecycleService) {
            return null;
        }

        return $lifecycle->storedPaymentLink($orderId, $paymentMethodId);
    }

    /**
     * Receive payment from payment system
     *
     * Handles callback from payment gateway after payment.
     * Usually called on user return or via webhook.
     *
     * @param msPayment $payment Payment method
     * @param PaymentProviderInterface|null $controller Payment controller (if null - will be loaded)
     * @param msOrder $order Order
     * @return array|bool Payment processing result or false on error
     */
    public function receivePayment(
        msPayment $payment,
        ?PaymentProviderInterface $controller,
        msOrder $order
    ) {
        if (!$controller instanceof PaymentProviderInterface) {
            $controller = $this->loadPaymentHandler($payment);
            if (!$controller) {
                return false;
            }
        }

        return $controller->receive($order);
    }

    /**
     * Calculate payment cost
     *
     * Delegates cost calculation to payment controller.
     * Controller can add commission for using this payment method.
     *
     * @param msPayment $payment Payment method
     * @param PaymentProviderInterface|null $controller Payment controller (if null - will be loaded)
     * @param msOrder $order Order
     * @param float $cost Current order cost
     * @return float Additional cost for payment method
     */
    public function calculatePaymentCost(
        msPayment $payment,
        ?PaymentProviderInterface $controller,
        msOrder $order,
        float $cost = 0.0
    ): float {
        if (!$controller instanceof PaymentProviderInterface) {
            $controller = $this->loadPaymentHandler($payment);
            if (!$controller) {
                return 0.0;
            }
        }

        return (float)$controller->getCost($order, $payment, $cost);
    }

    /**
     * Delete payment method with relationship cleanup
     *
     * Removes all payment method relationships with deliveries
     * from msDeliveryMember table before deletion
     *
     * @param msPayment $payment
     * @param array $ancestors
     * @return bool
     */
    public function removePayment(msPayment $payment, array $ancestors = []): bool
    {
        $paymentId = $payment->get('id');

        // Remove all payment method relationships with deliveries
        $this->modx->removeCollection(msDeliveryMember::class, [
            'payment_id' => $paymentId
        ]);

        $this->modx->log(
            modX::LOG_LEVEL_INFO,
            sprintf(
                'PaymentService: Deleted DeliveryMember relationships for payment method ID=%d "%s"',
                $paymentId,
                $payment->get('name')
            )
        );

        return true;
    }

    /**
     * Persist a payment attempt after a successful send() when the provider
     * returned an external id. DefaultPayment has neither payment_id nor
     * external_id and is left unchanged.
     *
     * @param array<string, mixed> $response
     */
    private function recordAttemptFromSend(msPayment $payment, msOrder $order, array $response): void
    {
        $data = is_array($response['data'] ?? null) ? $response['data'] : [];
        $externalId = $data['external_id'] ?? $data['payment_id'] ?? null;
        if (is_int($externalId) || is_float($externalId)) {
            $externalId = (string) $externalId;
        }
        if (!is_string($externalId) || $externalId === '') {
            return;
        }
        if (!$this->modx->services->has('ms3_payment_lifecycle')) {
            throw new \RuntimeException('ms3_payment_lifecycle is not registered');
        }
        $lifecycle = $this->modx->services->get('ms3_payment_lifecycle');
        if (!$lifecycle instanceof PaymentLifecycleService) {
            throw new \RuntimeException('ms3_payment_lifecycle is not a PaymentLifecycleService');
        }
        $class = $payment->get('class');
        $provider = is_string($class) && $class !== '' ? $class : $this->defaultControllerClass;
        $payload = [];
        $link = $data['payment_link'] ?? null;
        if (is_string($link) && $link !== '') {
            $payload['payment_link'] = $link;
        }
        $lifecycle->initiate(
            (int) $order->get('id'),
            (int) $payment->get('id'),
            $provider,
            (float) $order->get('cost'),
            is_string($data['currency'] ?? null) && $data['currency'] !== ''
                ? $data['currency']
                : $this->configuredCurrency(),
            $externalId,
            $payload
        );
    }

    /** Resolve a valid ISO 4217 code for the attempt log (#845 review). */
    private function configuredCurrency(): string
    {
        $code = strtoupper(trim((string) $this->modx->getOption('ms3_currency_code', null, 'RUB', true)));

        return preg_match('/^[A-Z]{3}$/', $code) === 1 ? $code : 'RUB';
    }
}
