<?php

declare(strict_types=1);

namespace Assistant\Security;

use Assistant\Core\Config;
use Assistant\Exception\AuthorizationException;

/**
 * Combines token scopes with server-wide permission switches.
 */
final class Authorization
{
    public function __construct(private readonly Config $config)
    {
    }

    public function scopeEnabled(string $scope): bool
    {
        if ($scope === 'read') {
            return true;
        }
        return $this->config->get('permissions.' . $scope, false) === true;
    }

    /**
     * @param list<string> $tokenScopes
     * @return list<string>
     */
    public function effectiveScopes(array $tokenScopes): array
    {
        $out = [];
        foreach (['read', 'write', 'delete', 'archive'] as $scope) {
            if (in_array($scope, $tokenScopes, true) && $this->scopeEnabled($scope)) {
                $out[] = $scope;
            }
        }
        return $out;
    }

    /**
     * @param list<string> $tokenScopes
     * @param list<string> $requiredScopes
     */
    public function assertAllowed(array $tokenScopes, array $requiredScopes, string $action): void
    {
        foreach ($requiredScopes as $scope) {
            if (!$this->scopeEnabled($scope)) {
                throw new AuthorizationException(sprintf(
                    'The "%s" capability is disabled on this server (permissions.%s=false).',
                    $scope,
                    $scope
                ));
            }
            if (!in_array($scope, $tokenScopes, true)) {
                throw new AuthorizationException(sprintf(
                    'This token is not authorized for "%s" (requires scope: %s).',
                    $action,
                    $scope
                ));
            }
        }
    }
}
