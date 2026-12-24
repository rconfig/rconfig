import { computed, getCurrentInstance } from "vue";

/**
 * Whether the signed-in account is an Admin. Call it from a component's setup.
 *
 * The server enforces access; this only avoids showing what would return 403.
 * The role is matched case insensitively, as User::isAdmin() does on the server,
 * and a missing role counts as not Admin.
 */
export function useIsAdmin() {
	const userRole = getCurrentInstance()?.appContext.config.globalProperties.$userRole ?? "";

	return computed(() => String(userRole).toLowerCase() === "admin");
}
