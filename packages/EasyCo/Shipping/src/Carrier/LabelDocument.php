<?php

namespace EasyCo\Shipping\Carrier;

use EasyCo\Shipping\Exceptions\InvalidCarrierDataException;

/**
 * A printable label: the PDF bytes, OR (module_api 1.3) a link to it. Exactly one of the two.
 *
 * A link is for a courier whose label lives on the courier's own page. It is a plain `https://` (or `http://`) URL; the CORE checks it before anyone follows it:
 * its host must be one of the courier's allowed hosts, an `http` URL is upgraded to `https` for such a host only, anything else is refused
 * (ShipmentService::label()). The link is never stored and never logged.
 */
final class LabelDocument
{
    public function __construct(public readonly string $pdf = '', public readonly ?string $url = null)
    {
        if ($pdf === '' && ($url === null || $url === '')) {
            throw InvalidCarrierDataException::field(self::class, 'pdf', 'must not be empty');
        }

        if ($pdf !== '' && $url !== null) {
            throw InvalidCarrierDataException::field(self::class, 'url', 'a label is bytes or a link, not both');
        }

        if ($url !== null && preg_match('#^https?://[^\s]{1,2000}$#Di', $url) !== 1) {
            throw InvalidCarrierDataException::field(self::class, 'url', 'must be an http(s) link');
        }
    }

    public static function link(string $url): self
    {
        return new self('', $url);
    }

    public function isLink(): bool
    {
        return $this->url !== null;
    }

    /** Neither the bytes nor the link are ever shown in a dump. */
    public function __debugInfo(): array
    {
        return ['bytes' => strlen($this->pdf), 'link' => $this->url !== null];
    }
}
