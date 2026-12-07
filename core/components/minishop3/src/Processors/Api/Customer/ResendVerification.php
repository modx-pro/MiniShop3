<?php

namespace MiniShop3\Processors\Api\Customer;

use MiniShop3\Services\Customer\AuthManager;
use MiniShop3\Services\Customer\EmailVerificationService;
use MODX\Revolution\Processors\Processor;

/**
 * ResendVerification - processor for resending verification email
 *
 * Sends new email with email confirmation token.
 * Protected from spam via cooldown in EmailVerificationService.
 *
 * @package MiniShop3\Processors\Api\Customer
 */
class ResendVerification extends Processor
{
    /**
     * @return array|string
     */
    public function process()
    {
        $email = trim($this->getProperty('email', ''));

        if (empty($email)) {
            return $this->failure($this->modx->lexicon('ms3_customer_err_email_required'));
        }

        /** @var AuthManager $authManager */
        $authManager = $this->modx->services->get('ms3_auth_manager');

        // Normalized lookup with legacy mixed-case fallback, same as login/registration (#1108)
        $customer = $authManager->findCustomerByEmailIncludingLegacyCase($email);

        if (!$customer) {
            return $this->success($this->modx->lexicon('ms3_email_verification_sent'));
        }

        /** @var EmailVerificationService $emailService */
        $emailService = $this->modx->services->get('ms3_email_verification_service');

        $result = $emailService->resendVerificationEmail($customer);

        if (!$result['success']) {
            return $this->failure($result['message']);
        }

        return $this->success($result['message']);
    }
}
