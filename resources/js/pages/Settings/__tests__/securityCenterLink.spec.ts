import { describe, expect, it, vi } from "vitest";
import { shallowMount } from "@vue/test-utils";

/**
 * Security Center is Admin only, so neither settings menu offers it to other accounts.
 */

vi.mock("vue-router", () => ({ useRouter: () => ({ push: vi.fn() }) }));

// @ts-ignore — SFC, no type declarations
import SidebarNav from "../SidebarNav.vue";
// @ts-ignore — SFC, no type declarations
import SidebarDropdownNav from "../SidebarDropdownNav.vue";

function render(component: any, userRole?: string) {
	return shallowMount(component, {
		props: component === SidebarNav ? { settingsActivePane: "/settings/system" } : {},
		global: {
			renderStubDefaultSlot: true,
			stubs: { Button: { template: "<button><slot /></button>" } },
			config: { globalProperties: (userRole === undefined ? {} : { $userRole: userRole }) as any },
		},
	}).text();
}

describe.each([
	["SidebarNav", SidebarNav],
	["SidebarDropdownNav", SidebarDropdownNav],
])("%s", (_name, component) => {
	it.each(["Admin", "admin"])("offers Security Center to the role %s", (role) => {
		expect(render(component, role)).toContain("Security Center");
	});

	it.each(["User", undefined])("hides only Security Center from the role %s", (role) => {
		const text = render(component, role);

		expect(text).toContain("Device Credentials");
		expect(text).not.toContain("Security Center");
	});
});
