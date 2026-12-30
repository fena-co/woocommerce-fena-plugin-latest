/* EU Banks Update 1.6.2 — Facial age verification via Fena Age API. */
(function () {
  var registry = window && window.wc && window.wc.wcBlocksRegistry;
  var wcSettings = window && window.wc && window.wc.wcSettings;
  var wpElement = window && window.wp && window.wp.element;

  if (!registry || !wcSettings || !wpElement) {
    return;
  }

  var registerPaymentMethod = registry.registerPaymentMethod;
  var getSetting = wcSettings.getSetting;
  var createElement = wpElement.createElement;
  var useEffect = wpElement.useEffect;
  var useState = wpElement.useState;

  var settings = getSetting('fena_payment_data', {});
  var labelText = settings.title || 'Fena';

  function Label(props) {
    var PaymentMethodLabel = props && props.components && props.components.PaymentMethodLabel;
    if (PaymentMethodLabel) {
      return createElement(PaymentMethodLabel, { text: labelText });
    }
    return createElement('span', null, labelText);
  }

  function Content(props) {
    var enabled = {
      bank: !!settings.pay_by_bank,
      card: false,
      checkout: false,
    };

    var first = enabled.bank ? 'bank' : 'bank';

    var methodState = useState(first);
    var selectedMethod = methodState[0];
    var setSelectedMethod = methodState[1];

    var checkState = useState('');
    var ageCheckId = checkState[0];
    var setAgeCheckId = checkState[1];

    var tokenState = useState('');
    var ageResultToken = tokenState[0];
    var setAgeResultToken = tokenState[1];

    var verifiedState = useState(false);
    var ageVerified = verifiedState[0];
    var setAgeVerified = verifiedState[1];

    var statusState = useState('');
    var ageStatus = statusState[0];
    var setAgeStatus = statusState[1];

    var ageVerificationEnabled = !!settings.age_verification_enabled;
    var ageVerificationHelp =
      settings.age_verification_help ||
      'Complete facial age verification before paying.';
    var ageRequiredMsg =
      settings.age_verification_required ||
      'Please verify your age before completing payment.';

    var eventRegistration = props && props.eventRegistration;
    var emitResponse = props && props.emitResponse;

    useEffect(
      function () {
        if (!ageVerificationEnabled) {
          return undefined;
        }

        function onVerified(payload) {
          setAgeCheckId((payload && payload.check_id) || '');
          setAgeResultToken((payload && payload.result_token) || '');
          setAgeVerified(true);
          setAgeStatus('Age verified');
        }

        function onDeclined() {
          setAgeCheckId('');
          setAgeResultToken('');
          setAgeVerified(false);
          setAgeStatus(
            'You do not meet the age requirement. Please contact the shop owner for details.'
          );
        }

        function onMessage(event) {
          var data = event && event.data;
          if (!data || data.source !== 'fena-age-verify') {
            return;
          }
          if (data.type === 'age_verified' && data.status === 'approved') {
            onVerified(data);
          } else if (data.type === 'age_declined') {
            onDeclined();
          }
        }

        window.addEventListener('message', onMessage);
        document.addEventListener('fena-age-verified', function (e) {
          onVerified((e && e.detail) || {});
        });
        document.addEventListener('fena-age-declined', onDeclined);

        return function () {
          window.removeEventListener('message', onMessage);
        };
      },
      [ageVerificationEnabled]
    );

    useEffect(
      function () {
        if (!eventRegistration || !emitResponse || !eventRegistration.onPaymentSetup) {
          return undefined;
        }

        var unsubscribe = eventRegistration.onPaymentSetup(function () {
          var paymentMethodData = {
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
              paymentMethodData: paymentMethodData,
            },
          };
        });

        return function () {
          if (typeof unsubscribe === 'function') {
            unsubscribe();
          }
        };
      },
      [
        eventRegistration,
        emitResponse,
        selectedMethod,
        ageCheckId,
        ageResultToken,
        ageVerified,
        ageVerificationEnabled,
        ageRequiredMsg,
      ]
    );

    var children = [];

    if (settings.description) {
      children.push(createElement('p', { key: 'desc' }, settings.description));
    }

    function radio(key, value, text) {
      return createElement(
        'label',
        { key: key, style: { display: 'block' } },
        createElement('input', {
          type: 'radio',
          name: 'fena_payment_type',
          value: value,
          checked: selectedMethod === value,
          onChange: function () {
            setSelectedMethod(value);
          },
        }),
        ' ',
        text
      );
    }

    if (enabled.bank) {
      children.push(radio('bank', 'bank', 'Pay by Bank'));
    }

    if (settings.card_checkout_unavailable) {
      children.push(
        createElement(
          'p',
          { key: 'unavailable', style: { margin: '8px 0 0', color: '#b32d2e' } },
          settings.card_checkout_unavailable_message ||
            'Unavailable — please use Pay by Bank.'
        )
      );
    }

    if (ageVerificationEnabled) {
      children.push(
        createElement(
          'div',
          {
            key: 'age-verification',
            className: 'fena-age-gate',
            style: { marginTop: '12px' },
            'data-fena-age-gate': '1',
          },
          createElement('p', null, createElement('strong', null, 'Age verification required')),
          createElement('p', { className: 'description' }, ageVerificationHelp),
          createElement(
            'button',
            {
              type: 'button',
              className: ageVerified ? 'fena-age-btn is-verified' : 'fena-age-btn',
              id: 'fena-age-verify-btn',
              onClick: function (e) {
                e.preventDefault();
                if (window.fenaAgeVerify && typeof window.fenaAgeVerify.openChooser === 'function') {
                  window.fenaAgeVerify.openChooser({
                    onVerified: function (payload) {
                      setAgeCheckId((payload && payload.check_id) || '');
                      setAgeResultToken((payload && payload.result_token) || '');
                      setAgeVerified(true);
                      setAgeStatus('Age verified');
                    },
                    onDeclined: function () {
                      setAgeCheckId('');
                      setAgeResultToken('');
                      setAgeVerified(false);
                      setAgeStatus(
                        'You do not meet the age requirement. Please contact the shop owner for details.'
                      );
                    },
                  });
                } else {
                  setAgeStatus('Age verification UI is still loading. Please wait a moment and try again.');
                }
              },
            },
            ageVerified ? 'Age verified' : 'Verify age'
          ),
          createElement(
            'p',
            {
              className: 'description' + (ageVerified ? ' is-ok' : ageStatus ? ' is-err' : ''),
              style: { marginTop: '8px' },
            },
            ageStatus
          ),
          createElement('input', {
            type: 'hidden',
            name: 'fena_age_check_id',
            id: 'fena_age_check_id',
            value: ageCheckId,
          }),
          createElement('input', {
            type: 'hidden',
            name: 'fena_age_result_token',
            id: 'fena_age_result_token',
            value: ageResultToken,
          })
        )
      );
    }

    return createElement('div', null, children);
  }

  registerPaymentMethod({
    name: 'fena_payment',
    label: createElement(Label, null),
    content: createElement(Content, null),
    edit: createElement(Content, null),
    canMakePayment: function () {
      return true;
    },
    ariaLabel: labelText,
    supports: {
      features: settings.supports || ['products'],
    },
  });
})();
