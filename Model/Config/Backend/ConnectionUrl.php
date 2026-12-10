<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Model\Config\Backend;

use LuigisboxAi\Integration\Model\Config;
use Laminas\Uri\Exception\ExceptionInterface as UriException;
use Laminas\Uri\Uri;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Value;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Registry;

/**
 * A URL the client secret is sent to, the API or the auth host: an `https://` URL with a host, or
 * `http://` too for a host on the machine itself (LOCAL_HOSTS). While a secret is saved, the URL
 * changes only together with the secret entered again in the same save, so that changing the setting
 * does not hand the saved secret to another host. On the command line, which has the secret at hand
 * anyway, the URL changes alone.
 */
class ConnectionUrl extends Value
{
    /** Hosts reached without leaving the machine, so a URL may name them over plain http. */
    private const LOCAL_HOSTS = ['localhost', '127.0.0.1', '::1', 'host.docker.internal'];

    public function __construct(
        Context $context,
        Registry $registry,
        ScopeConfigInterface $config,
        TypeListInterface $cacheTypeList,
        private readonly Config $settings,
        ?AbstractResource $resource = null,
        ?AbstractDb $resourceCollection = null,
        array $data = [],
        private readonly ?bool $commandLine = null,
    ) {
        parent::__construct($context, $registry, $config, $cacheTypeList, $resource, $resourceCollection, $data);
    }

    public function beforeSave()
    {
        $url = trim((string)$this->getValue());
        $this->setValue($url);
        if (!$this->isSecure($url)) {
            throw new LocalizedException(__(
                'The URL "%1" has to be a valid URL that starts with https:// and names a host, as the client '
                . 'secret is sent to it. Only localhost, 127.0.0.1, ::1 and host.docker.internal may be reached '
                . 'over http://.',
                $url
            ));
        }
        $oldUrl = trim($this->getOldValue());
        // Read when the setting is saved: a default worked out in the constructor is frozen by setup:di:compile.
        $commandLine = $this->commandLine ?? PHP_SAPI === 'cli';
        if (!$commandLine && $oldUrl !== '' && $url !== $oldUrl && $this->settings->clientSecret() !== ''
            && !$this->secretEnteredAgain()
        ) {
            throw new LocalizedException(__(
                'The URL "%1" can be changed only with the client secret entered again in the same save, as the '
                . 'secret is sent to it. Enter the client secret again, or contact Luigi\'s Box support for it.',
                $url
            ));
        }

        return parent::beforeSave();
    }

    /**
     * Whether the URL keeps the secret off plain http: https with a host, or a local host. The URL has to
     * be well formed, with no port or one from 1 to 65535: Laminas alone takes `:99999` as a port and
     * `:abc` as part of the host, so PHP's own parser has to read it too.
     */
    private function isSecure(string $url): bool
    {
        try {
            $uri = new Uri($url);
        } catch (UriException) {
            return false;
        }
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- reads the port Laminas misreads
        $parts = parse_url($url);
        if (!$uri->isValid() || $parts === false
            || (isset($parts['port']) && ($parts['port'] < 1 || $parts['port'] > 65535))
        ) {
            return false;
        }
        $scheme = strtolower((string)$uri->getScheme());
        $host = strtolower(trim((string)$uri->getHost(), '[]'));

        return $host !== ''
            && ($scheme === 'https' || ($scheme === 'http' && in_array($host, self::LOCAL_HOSTS, true)));
    }

    /** Whether the save brings a client secret typed in, not the masked one the field shows. */
    private function secretEnteredAgain(): bool
    {
        $secret = trim((string)$this->getFieldsetDataValue('client_secret'));

        return $secret !== '' && !preg_match('/^\*+$/', $secret);
    }
}
