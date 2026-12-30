/* EU Banks Update 1.6.2 — Facial age verification via Fena Age API. */
/**
 * EU Banks Update — Blocks checkout UI.
 * TEMP: Pay by Card / Fena Checkout forced off (Pay by Bank only).
 */
import { registerPaymentMethod } from '@woocommerce/blocks-registry';
import { getSetting } from '@woocommerce/settings';
import { useEffect, useState } from '@wordpress/element';

const settings = getSetting('fena_payment_data', {});

const FenaPaymentComponent = (props) => {
  const [selectedMethod, setSelectedMethod] = useState('bank');
  const [ageCheckId, setAgeCheckId] = useState('');
  const [ageResultToken, setAgeResultToken] = useState('');
  const [ageVerified, setAgeVerified] = useState(false);
  const [ageStatus, setAgeStatus] = useState('');
  const payByBank = settings.pay_by_bank !== false;
  const unavailableMessage =
    settings.card_checkout_unavailable_message ||
    'Unavailable — please use Pay by Bank.';
  const ageVerificationEnabled = !!settings.age_verification_enabled;
  const ageVerificationHelp =
    settings.age_verification_help ||
    'Verify your age before placing the order.';
  const ageRequiredMsg =
    settings.age_verification_required ||
    'Please verify your age before completing payment.';

  const eventRegistration = props && props.eventRegistration;
  const emitResponse = props && props.emitResponse;

  useEffect(() => {
    if (!ageVerificationEnabled) {
      return undefined;
    }

    const onVerified = (payload) => {
      setAgeCheckId((payload && payload.check_id) || '');
      setAgeResultToken((payload && payload.result_token) || '');
      setAgeVerified(true);
      setAgeStatus('Age verified');
    };
    const onDeclined = () => {
      setAgeCheckId('');
      setAgeResultToken('');
      setAgeVerified(false);
      setAgeStatus(
        'You do not meet the age requirement. Please contact the shop owner for details.'
      );
    };

    const onMessage = (event) => {
      const data = event && event.data;
      if (!data || data.source !== 'fena-age-verify') {
        return;
      }
      if (data.type === 'age_verified' && data.status === 'approved') {
        onVerified(data);
      } else if (data.type === 'age_declined') {
        onDeclined();
      }
    };

    const onCustomVerified = (e) => onVerified((e && e.detail) || {});

    window.addEventListener('message', onMessage);
    document.addEventListener('fena-age-verified', onCustomVerified);
    document.addEventListener('fena-age-declined', onDeclined);

    return () => {
      window.removeEventListener('message', onMessage);
      document.removeEventListener('fena-age-verified', onCustomVerified);
      document.removeEventListener('fena-age-declined', onDeclined);
    };
  }, [ageVerificationEnabled]);

  useEffect(() => {
    if (!eventRegistration || !emitResponse || !eventRegistration.onPaymentSetup) {
      return undefined;
    }

    const unsubscribe = eventRegistration.onPaymentSetup(() => {
      const paymentMethodData = {
        fena_payment_type: selectedMethod,
      };

      if (ageVerificationEnabled) {
        paymentMethodData.fena_age_check_id = ageCheckId;
        paymentMethodData.fena_age_result_token = ageResultToken;
      }

      if (ageVerificationEnabled && (!ageVerified || !ageCheckId || !ageResultToken)) {
        return {
          type: emitResponse.responseTypes.ERROR,
          message: ageRequiredMsg,
        };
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
    ageCheckId,
    ageResultToken,
    ageVerified,
    ageVerificationEnabled,
    ageRequiredMsg,
  ]);

  const openAgeChooser = (e) => {
    e.preventDefault();
    if (window.fenaAgeVerify && typeof window.fenaAgeVerify.openChooser === 'function') {
      window.fenaAgeVerify.openChooser({
        onVerified: (payload) => {
          setAgeCheckId((payload && payload.check_id) || '');
          setAgeResultToken((payload && payload.result_token) || '');
          setAgeVerified(true);
          setAgeStatus('Age verified');
        },
        onDeclined: () => {
          setAgeCheckId('');
          setAgeResultToken('');
          setAgeVerified(false);
          setAgeStatus(
            'You do not meet the age requirement. Please contact the shop owner for details.'
          );
        },
      });
      return;
    }
    setAgeStatus('Age verification UI is still loading. Please wait a moment and try again.');
  };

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
      {!!settings.card_checkout_unavailable && (
        <p style={{ margin: '8px 0 0', color: '#b32d2e' }}>{unavailableMessage}</p>
      )}
      {ageVerificationEnabled && (
        <div className="fena-age-gate" data-fena-age-gate="1">
          <div className="fena-age-gate__header">
            <div className="fena-age-gate__icon" aria-hidden="true">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
                <path d="M12 2a5 5 0 0 1 5 5v1h1a3 3 0 0 1 3 3v7a3 3 0 0 1-3 3H6a3 3 0 0 1-3-3v-7a3 3 0 0 1 3-3h1V7a5 5 0 0 1 5-5z" />
                <circle cx="12" cy="14" r="2" />
              </svg>
            </div>
            <div>
              <p className="fena-age-gate__title">Age verification required</p>
              <p className="fena-age-gate__text">{ageVerificationHelp}</p>
            </div>
          </div>
          <button
            type="button"
            className={'fena-age-btn' + (ageVerified ? ' is-verified' : '')}
            id="fena-age-verify-btn"
            onClick={openAgeChooser}
          >
            {ageVerified ? 'Age verified' : 'Verify age'}
          </button>
          <p className={'fena-age-gate__status' + (ageVerified ? ' is-ok' : ageStatus ? ' is-err' : '')}>
            {ageStatus}
          </p>
          <input type="hidden" name="fena_age_check_id" id="fena_age_check_id" value={ageCheckId} />
          <input
            type="hidden"
            name="fena_age_result_token"
            id="fena_age_result_token"
            value={ageResultToken}
          />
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
