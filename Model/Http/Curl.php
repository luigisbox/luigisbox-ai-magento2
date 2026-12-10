<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Model\Http;

use Magento\Framework\HTTP\Client\Curl as MagentoCurl;

/**
 * Magento's curl client, failing with a RequestFailed that says whether the request went out, and
 * reading the status and headers of the final answer, past a proxy's CONNECT answer and any 1xx.
 */
class Curl extends MagentoCurl
{
    /**
     * A request counts as gone out once curl wrote any of it. Behind a proxy, libcurl up to 7.88
     * counts the CONNECT it sent the proxy too, so a request that failed in the tunnel may count as
     * gone out, the safe side; one whose CONNECT the proxy refused (answered other than 2xx) never
     * went out.
     *
     * @param string $string
     * @return void
     * @throws RequestFailed
     */
    public function doError($string)
    {
        // Bytes of the request curl wrote: none when it failed before (DNS, connection, TLS), so it
        // never reached the server.
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- the handle Magento's client keeps
        $requestSize = $this->_ch ? (int)curl_getinfo($this->_ch, CURLINFO_REQUEST_SIZE) : 0;
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- the handle Magento's client keeps
        $connectCode = $this->_ch ? (int)curl_getinfo($this->_ch, CURLINFO_HTTP_CONNECTCODE) : 0;
        $tunnelRefused = $connectCode !== 0 && ($connectCode < 200 || $connectCode > 299);

        throw new RequestFailed((string)$string, $requestSize > 0 && !$tunnelRefused);
    }

    /**
     * Each status line starts the headers afresh, so the last answer's status and headers are read.
     *
     * @param resource $ch
     * @param string $data
     * @return int
     */
    protected function parseHeaders($ch, $data)
    {
        if (str_starts_with((string)$data, 'HTTP/')) {
            $this->_headerCount = 0;
            $this->_responseHeaders = [];
        }

        return parent::parseHeaders($ch, $data);
    }
}
