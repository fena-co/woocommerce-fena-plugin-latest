/* EU Banks Update 1.5.9 — Age verification (self-declared DOB). */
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
    // EU Banks Update — TEMP: force hide card/checkout in Blocks build.
    // Restore: card: !!settings.pay_by_card, checkout: !!settings.fena_checkout
    var enabled = {
      bank: !!settings.pay_by_bank,
      card: false,
      checkout: false,
    };

    var first = enabled.bank ? 'bank' : enabled.card ? 'card' : enabled.checkout ? 'checkout' : 'bank';

    var state = useState(first);
    var selectedMethod = state[0];
    var setSelectedMethod = state[1];

    var dobState = useState('');
    var dateOfBirth = dobState[0];
    var setDateOfBirth = dobState[1];

    var ageVerificationEnabled = !!settings.age_verification_enabled;
    var ageVerificationMaxDate = settings.age_verification_max_date || '';
    var ageVerificationLabel = settings.age_verification_label || 'Date of birth';
    var ageVerificationHelp =
      settings.age_verification_help ||
      'You must meet the minimum age. Self-declared only — not an ID check.';

    var eventRegistration = props && props.eventRegistration;
    var emitResponse = props && props.emitResponse;

    useEffect(
      function () {
        if (!eventRegistration || !emitResponse || !eventRegistration.onPaymentProcessing) {
          return;
        }

        var unsubscribe = eventRegistration.onPaymentProcessing(function () {
          var paymentMethodData = {
            fena_payment_type: selectedMethod,
          };

          if (ageVerificationEnabled) {
            paymentMethodData.fena_date_of_birth = dateOfBirth;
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
      [eventRegistration, emitResponse, selectedMethod, dateOfBirth, ageVerificationEnabled]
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

    // TEMP: card provider unavailable — restore by uncommenting below.
    /*
    if (enabled.card) {
      children.push(radio('card', 'card', 'Pay by Card'));
    }

    if (enabled.checkout) {
      children.push(radio('checkout', 'checkout', 'Fena Checkout'));
    }
    */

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
          { key: 'age-verification', style: { marginTop: '12px' } },
          createElement(
            'label',
            { htmlFor: 'fena_date_of_birth_blocks' },
            createElement('strong', null, ageVerificationLabel)
          ),
          createElement('br', null),
          createElement('input', {
            type: 'date',
            id: 'fena_date_of_birth_blocks',
            name: 'fena_date_of_birth',
            required: true,
            max: ageVerificationMaxDate || undefined,
            value: dateOfBirth,
            onChange: function (event) {
              setDateOfBirth(event.target.value);
            },
            style: { maxWidth: '220px', padding: '6px 8px', marginTop: '4px' },
          }),
          createElement(
            'p',
            { className: 'description', style: { margin: '6px 0 0' } },
            ageVerificationHelp
          )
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
