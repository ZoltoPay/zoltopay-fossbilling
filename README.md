# Zoltopay for FOSSBilling

Cryptocurrency payments for FOSSBilling invoices.

1. Unpack the archive into the FOSSBilling folder (the files go to `library/Payment/Adapter/Zoltopay`).
2. In the Zoltopay dashboard create a store for this site.
3. In FOSSBilling open System, Payment gateways, New payment gateway and enable Zoltopay.
4. Paste the API key and the webhook secret, then set the callback URL shown on that page as the Callback URL of the store.

Invoice currencies: USD, EUR, RUB, UAH, KZT, TRY, GBP, AED, CNY, INR.

The amount of a paid invoice is added to the client balance and the invoice is paid from it. If the invoice total has grown since the payment, the money stays on the balance. An underpaid invoice stays unpaid: check it in the Zoltopay dashboard. Subscriptions and refunds are not supported.

Updating from 1.0.0: delete `library/Payment/Adapter/Zoltopay/compat.php`, it is in the `lib` folder now.

If a payment was not recorded, open the transaction in FOSSBilling and process it again: nothing is credited twice.
