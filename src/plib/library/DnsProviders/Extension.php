<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders;

final class Extension
{
    public const ID = 'dns-providers';
    public const NAME = 'DNS Providers';
    public const VERSION = '0.1.2';

    /**
     * Key of the sub-form injected into Plesk's own forms.
     *
     * Zend strips every non-alphanumeric character from the key when it names
     * the fields (`<key>[field]`), while Plesk's frontend collects the values
     * of an embedded form by matching field names against the original key. A
     * key such as `dns-providers` therefore renders, but always submits empty
     * values.
     */
    public const FORM_KEY = 'dnsproviders';

    private function __construct()
    {
    }
}
