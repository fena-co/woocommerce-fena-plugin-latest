/* EU Banks Update 1.5.7 — TortoiseSVN touch (no webhook RSA in this package). */
/**
 * EU Banks Update — Blocks checkout UI.
 * TEMP: Pay by Card / Fena Checkout forced off (Pay by Bank only).
 * Restore: use settings.pay_by_card / settings.fena_checkout and uncomment the radio blocks below.
 */
import { registerPaymentMethod } from '@woocommerce/blocks-registry';
import { getSetting } from '@woocommerce/settings';
import { useState } from '@wordpress/element';

const settings = getSetting('fena_payment_data', {});

const FenaPaymentComponent = () => {
  const [selectedMethod, setSelectedMethod] = useState('bank');
  const payByBank = settings.pay_by_bank !== false;
  // EU Banks Update — TEMP: card/checkout unavailable.
  // const payByCard = !!settings.pay_by_card;
  // const fenaCheckout = !!settings.fena_checkout;
  const payByCard = false;
  const fenaCheckout = false;
  const unavailableMessage =
    settings.card_checkout_unavailable_message ||
    'Unavailable — please use Pay by Bank.';

  return (
    <div>
      <p>{settings.description}</p>
      {payByBank && (
        <>
          <label>
            <input
              type="radio"
              name="fena_payment_type"
              value="bank"
              checked={selectedMethod === 'bank'}
              onChange={() => setSelectedMethod('bank')}
            />{' '}
            Pay by Bank
          </label>
          <br />
        </>
      )}
      {/*
      {payByCard && (
        <>
          <label>
            <input
              type="radio"
              name="fena_payment_type"
              value="card"
              checked={selectedMethod === 'card'}
              onChange={() => setSelectedMethod('card')}
            />{' '}
            Pay by Card
          </label>
          <br />
        </>
      )}
      {fenaCheckout && (
        <label>
          <input
            type="radio"
            name="fena_payment_type"
            value="checkout"
            checked={selectedMethod === 'checkout'}
            onChange={() => setSelectedMethod('checkout')}
          />{' '}
          Fena Checkout
        </label>
      )}
      */}
      {!!settings.card_checkout_unavailable && (
        <p style={{ margin: '8px 0 0', color: '#b32d2e' }}>{unavailableMessage}</p>
      )}
    </div>
  );
};

registerPaymentMethod({
  name: 'fena_payment',
  label: settings.title,
  content: <FenaPaymentComponent />,
  edit: <FenaPaymentComponent />,
  canMakePayment: () => true,
  ariaLabel: settings.title,
  supports: {
    features: ['products'],
  },
});
