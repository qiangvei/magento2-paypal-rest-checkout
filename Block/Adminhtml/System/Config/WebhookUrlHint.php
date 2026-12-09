<?php
declare(strict_types=1);

namespace Mohan\PaypalRest\Block\Adminhtml\System\Config;

use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Magento\Framework\View\Helper\SecureHtmlRenderer;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Read-only hint: renders the exact webhook URL to paste into the PayPal
 * Developer Dashboard, derived from the current store view's base URL.
 */
class WebhookUrlHint extends Field
{
    private const WEBHOOK_PATH = '/mohanpaypalrest/webhooks/index/';
    private const CONFIG_SANDBOX = 'mohan_paypalrest/api/sandbox';
    private const CONFIG_WEBHOOK_ID = 'mohan_paypalrest/api/webhook_id';
    private const CONFIG_SKIP = 'mohan_paypalrest/api/skip_verification_sandbox';
    private const CONFIG_SECURE_BASE = 'web/secure/base_url';
    private const CONFIG_UNSECURE_BASE = 'web/unsecure/base_url';
    private const CONFIG_USE_SECURE = 'web/secure/use_in_frontend';

    public function __construct(
        \Magento\Backend\Block\Template\Context $context,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly StoreManagerInterface $storeManager,
        private readonly SecureHtmlRenderer $secureRenderer,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    protected function _getElementHtml(AbstractElement $element)
    {
        $scope = (string)($element->getScope() ?: ScopeConfigInterface::SCOPE_TYPE_DEFAULT);
        $scopeId = $element->getScopeId();
        if ($scope === ScopeConfigInterface::SCOPE_TYPE_DEFAULT) {
            $scopeId = null;
        }

        $useSecure = (bool)$this->scopeConfig->getValue(self::CONFIG_USE_SECURE, $scope, $scopeId);
        $secureBase = trim((string)$this->scopeConfig->getValue(self::CONFIG_SECURE_BASE, $scope, $scopeId));
        $unsecureBase = trim((string)$this->scopeConfig->getValue(self::CONFIG_UNSECURE_BASE, $scope, $scopeId));
        $baseUrl = ($useSecure && $secureBase !== '') ? $secureBase : $unsecureBase;
        if ($baseUrl === '') {
            $baseUrl = (string)$this->storeManager->getStore()->getBaseUrl();
        }
        $webhookUrl = rtrim($baseUrl, '/') . self::WEBHOOK_PATH;

        $sandbox = (bool)$this->scopeConfig->getValue(self::CONFIG_SANDBOX, $scope, $scopeId);
        $webhookId = trim((string)$this->scopeConfig->getValue(self::CONFIG_WEBHOOK_ID, $scope, $scopeId));
        $skip = (bool)$this->scopeConfig->getValue(self::CONFIG_SKIP, $scope, $scopeId);

        $host = (string)parse_url($webhookUrl, PHP_URL_HOST);
        $isLocal = $this->isLocalHost($host);

        $html = '<div class="mohan-webhook-hint" style="padding:10px 12px;background:#f8f9fa;'
            . 'border:1px solid #d6d6d6;border-radius:3px;">';
        $html .= '<div style="font-weight:600;margin-bottom:8px;">'
            . $this->escapeHtml(__('Webhook URL to paste in PayPal Developer Dashboard')) . '</div>';

        $html .= '<div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">';
        $html .= '<input type="text" id="mohan-webhook-url-input" readonly="readonly"'
            . ' style="flex:1;min-width:280px;font-family:monospace;font-size:12px;padding:6px;'
            . 'background:#fff;border:1px solid #ccc;"'
            . ' value="' . $this->escapeHtmlAttr($webhookUrl) . '" />';
        $html .= '<button type="button" id="mohan-webhook-copy-btn" class="action secondary"'
            . ' style="padding:6px 14px;cursor:pointer;">'
            . $this->escapeHtml(__('Copy')) . '</button>';
        $html .= '</div>';

        $html .= '<div style="margin-top:8px;font-size:12px;color:#555;">'
            . $this->escapeHtml(__('Mode: %1', $sandbox ? __('Sandbox') : __('Live')))
            . ' &nbsp;|&nbsp; '
            . $this->escapeHtml(__('Generated from this Store View base URL')) . '</div>';

        $notes = [];
        if ($webhookId === '') {
            $notes[] = ['warn', __('Webhook ID is empty. Real signed notifications will be rejected with HTTP 400. Create the webhook and paste its ID above.')];
        }
        if ($sandbox && $skip) {
            $notes[] = ['warn', __('Sandbox verification skip is ON: you can test locally without a Webhook ID. Live mode ALWAYS verifies.')];
        }
        if ($isLocal) {
            $notes[] = ['warn', __('This URL is local/private. PayPal cannot reach it from the internet. Use a public HTTPS URL or a tunnel that forwards to this path.')];
        }
        if (!$notes) {
            $notes[] = ['ok', __('Configuration looks ready. Subscribe CHECKOUT.ORDER.APPROVED, PAYMENT.CAPTURE.COMPLETED, PAYMENT.CAPTURE.REFUNDED and PAYMENT.CAPTURE.REVERSED.')];
        }
        foreach ($notes as $note) {
            $color = $note[0] === 'warn' ? '#9c6500' : '#2e7d32';
            $html .= '<div style="margin-top:6px;font-size:12px;color:' . $color . ';">'
                . $this->escapeHtml($note[1]) . '</div>';
        }
        $html .= '</div>';

        // CSP-safe: event handler is emitted as a separate signed script tag.
        $js = <<<'JS'
var input = document.getElementById('mohan-webhook-url-input');
var btn = this;
if (input && btn) {
    input.focus();
    input.select();
    var done = false;
    try { done = document.execCommand('copy'); } catch (e) {}
    btn.textContent = done ? 'Copied' : 'Select manually';
    setTimeout(function () { btn.textContent = 'Copy'; }, 1500);
}
JS;
        $html .= $this->secureRenderer->renderEventListenerAsTag(
            'onclick',
            $js,
            'button#mohan-webhook-copy-btn'
        );

        return $html;
    }

    private function isLocalHost(string $host): bool
    {
        if ($host === '') {
            return false;
        }
        $host = strtolower($host);
        if (in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
            return true;
        }
        if (preg_match('/(^|\.)(local|test|internal|localhost)(\.|$)/', $host)) {
            return true;
        }
        if (preg_match('/^10\./', $host) || preg_match('/^192\.168\./', $host)) {
            return true;
        }
        if (preg_match('/^172\.(1[6-9]|2\d|3[01])\./', $host)) {
            return true;
        }
        return (bool)preg_match('/^169\.254\./', $host);
    }
}
