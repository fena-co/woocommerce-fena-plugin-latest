<?php
// EU Banks Update 1.5.7 — TortoiseSVN touch (no webhook RSA in this package).


namespace Fena\PaymentSDK;


class Error
{
    private $code;
    private $message;

    /**
     * Error constructor.
     * @param $code
     */
    public function __construct($code)
    {
        $this->code = $code[0];
        $this->message = $code[1];
    }

    /**
     * @return mixed
     */
    public function getCode()
    {
        return $this->code;
    }

    /**
     * @return mixed
     */
    public function getMessage()
    {
        return $this->message;
    }
}