<?php
// EU Banks Update 1.5.7 — TortoiseSVN touch (no webhook RSA in this package).

namespace FenaCommerceGateway;

/**
 * Centralized logging class for Fena Payment Gateway.
 * Logs are written to WooCommerce's log directory when enabled.
 */
class FenaLogger
{
    private static $instance = null;
    private $logger = null;
    private $enabled = false;
    private const LOG_SOURCE = 'fena-payment';

    private function __construct()
    {
        $this->logger = wc_get_logger();
        $this->enabled = $this->isLoggingEnabled();
    }

    /**
     * Get singleton instance
     */
    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Check if logging is enabled in plugin settings
     */
    private function isLoggingEnabled(): bool
    {
        $settings = get_option('woocommerce_fena_payment_settings', []);
        return isset($settings['enable_logging']) && $settings['enable_logging'] === 'yes';
    }

    /**
     * Refresh enabled status (call after settings change)
     */
    public function refreshStatus(): void
    {
        $this->enabled = $this->isLoggingEnabled();
    }

    /**
     * Log a debug message
     */
    public function debug(string $message, array $context = []): void
    {
        if (!$this->enabled) {
            return;
        }
        $this->logger->debug($this->formatMessage($message, $context), ['source' => self::LOG_SOURCE]);
    }

    /**
     * Log an info message
     */
    public function info(string $message, array $context = []): void
    {
        if (!$this->enabled) {
            return;
        }
        $this->logger->info($this->formatMessage($message, $context), ['source' => self::LOG_SOURCE]);
    }

    /**
     * Log a warning message
     */
    public function warning(string $message, array $context = []): void
    {
        if (!$this->enabled) {
            return;
        }
        $this->logger->warning($this->formatMessage($message, $context), ['source' => self::LOG_SOURCE]);
    }

    /**
     * Log an error message
     */
    public function error(string $message, array $context = []): void
    {
        if (!$this->enabled) {
            return;
        }
        $this->logger->error($this->formatMessage($message, $context), ['source' => self::LOG_SOURCE]);
    }

    /**
     * Log a critical error (always logged regardless of setting)
     */
    public function critical(string $message, array $context = []): void
    {
        $this->logger->critical($this->formatMessage($message, $context), ['source' => self::LOG_SOURCE]);
    }

    /**
     * Format message with context
     */
    private function formatMessage(string $message, array $context = []): string
    {
        if (empty($context)) {
            return $message;
        }

        $contextStr = '';
        foreach ($context as $key => $value) {
            if (is_array($value) || is_object($value)) {
                $value = wp_json_encode($value);
            }
            $contextStr .= " [{$key}: {$value}]";
        }

        return $message . $contextStr;
    }

    /**
     * Check if logging is currently enabled
     */
    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * Get the log file path for display in admin
     */
    public static function getLogFilePath(): string
    {
        $upload_dir = wp_upload_dir();
        $log_dir = $upload_dir['basedir'] . '/wc-logs/';
        return $log_dir . self::LOG_SOURCE . '-*.log';
    }
}

