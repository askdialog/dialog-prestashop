<?php
// What Logger needs to find the module's logs turned off

namespace PrestaShop\PrestaShop\Core\Configuration {
    interface DataConfigurationInterface
    {
    }
}

namespace {
    class Configuration
    {
        public static function get()
        {
            return false;
        }
    }
}
