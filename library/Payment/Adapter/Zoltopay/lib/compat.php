<?php
// Releases up to 0.8 do not have this interface.
namespace FOSSBilling\Payment;

if (!interface_exists(JsonWebhookAuthenticatorInterface::class)) {
    interface JsonWebhookAuthenticatorInterface
    {
        public function authenticateJsonWebhook(array $data): void;
    }
}
