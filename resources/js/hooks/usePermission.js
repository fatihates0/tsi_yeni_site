import { useCallback, useMemo } from 'react';
import { useApp } from '../context/AppContext';

export function usePermission() {
    const { user } = useApp();

    const adminStatus = user?.admin_status ?? null;
    const isAdmin = Boolean(
        user &&
        (user.is_admin ?? user.role === 'admin') &&
        adminStatus !== 'suspended'
    );
    const isSuperAdmin = Boolean(isAdmin && user?.is_super_admin);
    const hierarchyLevel = Number(user?.hierarchy_level ?? 0);

    const roles = useMemo(
        () => (Array.isArray(user?.roles) ? user.roles : []),
        [user?.roles]
    );

    const permissions = useMemo(
        () => (Array.isArray(user?.permissions) ? user.permissions : []),
        [user?.permissions]
    );

    const hasPermission = useCallback(
        (key) => {
            if (!isAdmin) return false;
            if (!key) return true;
            if (isSuperAdmin || permissions.includes('*')) return true;
            return permissions.includes(key);
        },
        [isAdmin, isSuperAdmin, permissions]
    );

    const hasAnyPermission = useCallback(
        (keys) => {
            if (!isAdmin) return false;
            if (!keys) return true;
            if (typeof keys === 'string') return hasPermission(keys);
            if (!Array.isArray(keys) || keys.length === 0) return true;
            return keys.some((k) => hasPermission(k));
        },
        [isAdmin, hasPermission]
    );

    const hasAllPermissions = useCallback(
        (keys) => {
            if (!isAdmin) return false;
            if (!keys) return true;
            if (typeof keys === 'string') return hasPermission(keys);
            if (!Array.isArray(keys) || keys.length === 0) return true;
            return keys.every((k) => hasPermission(k));
        },
        [isAdmin, hasPermission]
    );

    return {
        isAdmin,
        isSuperAdmin,
        hierarchyLevel,
        adminStatus,
        roles,
        permissions,
        hasPermission,
        hasAnyPermission,
        hasAllPermissions,
    };
}

export default usePermission;
