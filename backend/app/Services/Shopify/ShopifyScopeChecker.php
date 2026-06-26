<?php

namespace App\Services\Shopify;

use App\Models\Shop;

class ShopifyScopeChecker
{
    /**
     * @return list<string>
     */
    public function requiredScopes(): array
    {
        return array_values(array_filter(array_map('trim', config('shopify.scopes', []))));
    }

    /**
     * @return list<string>
     */
    public function grantedScopes(Shop $shop): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $shop->scopes))));
    }

    /**
     * @return list<string>
     */
    public function missingScopes(Shop $shop): array
    {
        $required = $this->requiredScopes();
        $granted  = $this->grantedScopes($shop);

        $allGranted = $granted;
        foreach ($granted as $g) {
            if (str_starts_with($g, 'write_')) {
                $r = 'read_' . substr($g, 6);
                if (!in_array($r, $allGranted, true)) {
                    $allGranted[] = $r;
                }
            }
        }

        return array_values(array_diff($required, $allGranted));
    }

    public function hasAllRequiredScopes(Shop $shop): bool
    {
        return count($this->missingScopes($shop)) === 0;
    }

    public function hasScope(Shop $shop, string $scope): bool
    {
        $scope = trim($scope);
        if ($scope === '') {
            return false;
        }

        return in_array($scope, $this->grantedScopes($shop), true);
    }

    /**
     * Merge scopes returned from Shopify OAuth with scopes already stored on the shop.
     * Re-authorization often returns only newly granted scopes — replacing the stored
     * list would drop previously granted permissions and cause redirect loops.
     */
    public function mergeScopes(Shop $shop, mixed $scopesFromToken): string
    {
        $fromToken = [];
        if (is_string($scopesFromToken) && trim($scopesFromToken) !== '') {
            $fromToken = array_values(array_filter(array_map('trim', explode(',', $scopesFromToken))));
        }

        $merged = array_values(array_unique(array_merge($this->grantedScopes($shop), $fromToken)));

        if (count($merged) === 0) {
            return implode(',', $this->requiredScopes());
        }

        return implode(',', $merged);
    }
}
