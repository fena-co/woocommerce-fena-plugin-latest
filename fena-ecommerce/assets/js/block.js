/* EU Banks Update 1.5.9 — Age verification (self-declared DOB). */
/**
 * EU Banks Update — Blocks checkout UI.
 * TEMP: Pay by Card / Fena Checkout forced off (Pay by Bank only).
 * Restore: use settings.pay_by_card / settings.fena_checkout and uncomment the radio blocks below.
 */
import { registerPaymentMethod } from '@woocommerce/blocks-registry';
import { getSetting } from '@woocommerce/settings';
import { useEffect, useState } from '@wordpress/element';

const settings = getSetting('fena_payment_data', {});

const FenaPaymentComponent = (props) => {
  const [selectedMethod, setSelectedMethod] = useState('bank');
  const [dateOfBirth, setDateOfBirth] = useState('');
  const payByBank = settings.pay_by_bank !== false;
  // EU Banks Update — TEMP: card/checkout unavailable.
  // const payByCard = !!settings.pay_by_card;
  // const fenaCheckout = !!settings.fena_checkout;
  const payByCard = false;
  const fenaCheckout = false;
  const unavailableMessage =
    settings.card_checkout_unavailable_message ||
    'Unavailable — please use Pay by Bank.';
  const ageVerificationEnabled = !!settings.age_verification_enabled;
  const ageVerificationMaxDate = settings.age_verification_max_date || '';
  const ageVerificationLabel = settings.age_verification_label || 'Date of birth';
  const ageVerificationHelp =
    settings.age_verification_help ||
    'You must meet the minimum age. Self-declared only — not an ID check.';

  const eventRegistration = props && props.eventRegistration;
  const emitResponse = props && props.emitResponse;

  useEffect(() => {
    if (!eventRegistration || !emitResponse || !eventRegistration.onPaymentProcessing) {
      return undefined;
    }

    const unsubscribe = eventRegistration.onPaymentProcessing(() => {
      const paymentMethodData = {
        fena_payment_type: selectedMethod,
      };

      if (ageVerificationEnabled) {
        paymentMethodData.fena_date_of_birth = dateOfBirth;
      }

      return {
        type: emitResponse.responseTypes.SUCCESS,
        meta: {
          paymentMethodData,
        },
      };
    });

    return () => {
      if (typeof unsubscribe === 'function') {
        unsubscribe();
      }
    };
  }, [
    eventRegistration,
    emitResponse,
    selectedMethod,
    dateOfBirth,
    ageVerificationEnabled,
  ]);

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
      {ageVerificationEnabled && (
        <div style={{ marginTop: '12px' }}>
          <label htmlFor="fena_date_of_birth_blocks">
            <strong>{ageVerificationLabel}</strong>
          </label>
          <br />
          <input
            type="date"
            id="fena_date_of_birth_blocks"
            name="fena_date_of_birth"
            required
            max={ageVerificationMaxDate || undefined}
            value={dateOfBirth}
            onChange={(event) => setDateOfBirth(event.target.value)}
            style={{ maxWidth: '220px', padding: '6px 8px', marginTop: '4px' }}
          />
          <p className="description" style={{ margin: '6px 0 0' }}>
            {ageVerificationHelp}
          </p>
        </div>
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
