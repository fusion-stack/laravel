<?php

namespace FusionStack\Laravel\Webhooks;

use Closure;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Utils;
use Psr\Http\Message\RequestInterface;

/**
 * The Guzzle handler webhooks are sent with unless `api.webhooks.allow_private_addresses` is on.
 * An endpoint's URL may come from a user, so a delivery must not reach what only the server can:
 * the handler refuses a host that is, or resolves to, an address outside the public internet,
 * such as loopback, a private network or a cloud metadata service. It then connects only to the
 * addresses it checked, so a second DNS answer cannot move the request somewhere else.
 *
 * As the request's handler it sits beneath Http::fake(), so faked requests never reach it.
 *
 * @internal
 */
final readonly class PublicAddressHandler
{
    /**
     * @param  (Closure(RequestInterface, array<string, mixed>): PromiseInterface)|null  $handler  Sends the request. Null uses Guzzle's default.
     * @param  (Closure(string): list<string>)|null  $resolver  The addresses of a host name. Null asks the system's resolver.
     */
    public function __construct(
        private ?Closure $handler = null,
        private ?Closure $resolver = null,
    ) {}

    /**
     * @param  array<string, mixed>  $options
     */
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        $uri = $request->getUri();
        $host = trim($uri->getHost(), '[]');
        $literal = filter_var($host, FILTER_VALIDATE_IP) !== false;
        $addresses = $literal ? [$host] : ($this->resolver ?? self::resolve(...))($host);

        if ($addresses === []) {
            throw new ConnectException("The endpoint's host [{$host}] could not be resolved, so the webhook was not sent.", $request);
        }

        if (! array_all($addresses, self::isPublic(...))) {
            throw new ConnectException("The endpoint's host [{$host}] is not on the public internet, so the webhook was not sent.", $request);
        }

        // Pin the connection to the checked addresses. Only the curl handlers read this option;
        // without the curl extension the host is checked but resolved again to connect.
        if (! $literal && defined('CURLOPT_RESOLVE')) {
            $port = $uri->getPort() ?? ($uri->getScheme() === 'https' ? 443 : 80);
            $curl = is_array($options['curl'] ?? null) ? $options['curl'] : [];
            $curl[CURLOPT_RESOLVE] = ["{$host}:{$port}:".implode(',', $addresses)];
            $options['curl'] = $curl;
        }

        return ($this->handler ?? Utils::chooseHandler())($request, $options);
    }

    /**
     * Whether an IP address is on the public internet: globally reachable, as RFC 6890 lists
     * them. A NAT64 address counts as the IPv4 address it carries, which is where it connects.
     */
    public static function isPublic(string $address): bool
    {
        $packed = inet_pton($address);

        if ($packed === false) {
            return false;
        }

        // 64:ff9b::/96 carries an IPv4 address in its last four bytes; the rest of 64:ff9b::/32,
        // such as 64:ff9b:1::/48, is for local use.
        if (strlen($packed) === 16 && str_starts_with($packed, "\x00\x64\xff\x9b")) {
            return substr($packed, 4, 8) === str_repeat("\x00", 8) && self::isPublic((string) inet_ntop(substr($packed, 12)));
        }

        return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false;
    }

    /**
     * IPv4 addresses from the system's resolver, which reads the hosts file as the connection
     * would, and IPv6 addresses from DNS.
     *
     * @return list<string>
     */
    private static function resolve(string $host): array
    {
        $ipv4 = gethostbynamel($host);
        $records = @dns_get_record($host, DNS_AAAA);
        $ipv6 = array_filter(array_column($records === false ? [] : $records, 'ipv6'), is_string(...));

        return [...($ipv4 === false ? [] : $ipv4), ...array_values($ipv6)];
    }
}
