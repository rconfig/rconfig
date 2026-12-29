import { describe, expect, it, vi } from "vitest";
import { flushPromises, shallowMount } from "@vue/test-utils";
import { ref } from "vue";

/**
 * The log viewer and Horizon are Admin only. The server enforces it. The menu
 * must not offer links that would open a 403 page.
 */

vi.mock("vue-router", () => ({ useRouter: () => ({ push: vi.fn() }) }));
vi.mock("@/pages/Configs/useConfigs", () => ({ useConfigs: () => ({ viewItems: [] }) }));
vi.mock("@/pages/Inventory/useInventory", () => ({ useInventory: () => ({ viewItems: [] }) }));
vi.mock("../useNavigationSide", () => ({
	useNavigationSide: () => ({
		sideNavSettingsIsOpen: ref(true),
		sideNavExtLinksIsOpen: ref(true),
		sideNavFavLinksIsOpen: ref(true),
		externalLinks: ref([]),
		externalLinksDialogKey: ref(0),
		favoritesStore: { favorites: [], toggleFavorite: vi.fn() },
		notificationsLength: ref(0),
		panelElement: ref(null),
		closeNav: vi.fn(),
		closeExtDialog: vi.fn(),
		removeExternalLink: vi.fn(),
		notificationsCount: vi.fn(),
		navToSettingsUpgrade: vi.fn(),
		openSheet: vi.fn(),
	}),
}));

// @ts-ignore — SFC, no type declarations
import NavigationSide from "../NavigationSide.vue";

vi.stubGlobal("ResizeObserver", class {
	observe() {}
	disconnect() {}
});

const RouterLink = { name: "RouterLink", props: ["to"], template: '<a :href="to"><slot /></a>' };

async function render(userRole?: string) {
	const wrapper = shallowMount(NavigationSide, {
		global: {
			renderStubDefaultSlot: true,
			config: { globalProperties: (userRole === undefined ? {} : { $userRole: userRole }) as any },
			provide: { userid: 1 },
			mocks: { $route: { name: "Home", path: "/" } },
			stubs: { RouterLink, "router-link": RouterLink, "resizable-panel": { template: "<div><slot /></div>" } },
		},
	});
	await flushPromises();

	return wrapper.html();
}

const adminOnly = ["/log-viewer", "/horizon/dashboard"];

describe("Admin only links in the side menu", () => {
	it.each(["Admin", "admin"])("shows them to the role %s", async (role) => {
		const html = await render(role);

		adminOnly.forEach((link) => expect(html).toContain(link));
	});

	it.each(["User", undefined])("hides them from the role %s", async (role) => {
		const html = await render(role);

		expect(html).toContain("rConfig.com");
		adminOnly.forEach((link) => expect(html).not.toContain(link));
	});
});
