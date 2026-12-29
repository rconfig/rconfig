import { beforeEach, describe, expect, it, vi } from "vitest";
import { flushPromises, shallowMount } from "@vue/test-utils";

/**
 * Data Purge is Admin only. The server enforces it. Other accounts get no link to the
 * page, and the page itself shows a notice and makes no request.
 */

const { axiosGet } = vi.hoisted(() => ({ axiosGet: vi.fn() }));
vi.mock("axios", () => ({ default: { get: axiosGet } }));
vi.mock("vue-router", () => ({ useRouter: () => ({ push: vi.fn() }) }));

// @ts-ignore — SFC, no type declarations
import SidebarNav from "../SidebarNav.vue";
// @ts-ignore — SFC, no type declarations
import SidebarDropdownNav from "../SidebarDropdownNav.vue";
// @ts-ignore — SFC, no type declarations
import DataPurgePanel from "../Panels/DataPurgePanel.vue";
// @ts-ignore — SFC, no type declarations
import DataPurgeRunHistoryPanel from "../Panels/DataPurgeRunHistoryPanel.vue";
// @ts-ignore — SFC, no type declarations
import DataPurgeButton from "@/pages/Shared/Buttons/DataPurgeButton.vue";
// @ts-ignore — SFC, no type declarations
import ViewPaneDropdown from "@/pages/Inventory/Shared/Dropdowns/ViewPaneDropdown.vue";

async function render(component: any, userRole: string | undefined, props = {}) {
	const wrapper = shallowMount(component, {
		props,
		global: {
			renderStubDefaultSlot: true,
			provide: { formatters: {} },
			stubs: { Button: { template: "<button><slot /></button>" }, RcBadge: true, RcIcon: true },
			config: { globalProperties: { $rconfigDocsUrl: "", ...(userRole === undefined ? {} : { $userRole: userRole }) } as any },
		},
	});
	await flushPromises();

	return wrapper;
}

beforeEach(() => {
	axiosGet.mockReset();
	axiosGet.mockResolvedValue({ data: { data: [], total: 0, current_page: 1, last_page: 1, per_page: 25 } });
});

describe.each([
	["SidebarNav", SidebarNav, { settingsActivePane: "/settings/system" }, "Data Purge"],
	["SidebarDropdownNav", SidebarDropdownNav, {}, "Data Purge"],
	["DataPurgeButton", DataPurgeButton, { srcName: "configs" }, "Purge and Retention"],
	["ViewPaneDropdown", ViewPaneDropdown, { rowData: { id: 1, status: 1 } }, "Purge Failed Configs"],
])("the link in %s", (_name, component, props, label) => {
	it.each(["Admin", "admin"])("shows for the role %s", async (role) => {
		expect((await render(component, role, props)).text()).toContain(label);
	});

	it.each(["User", undefined])("is hidden from the role %s", async (role) => {
		expect((await render(component, role, props)).text()).not.toContain(label);
	});
});

describe("the Data Purge pages", () => {
	it("loads the settings for an Admin", async () => {
		const wrapper = await render(DataPurgePanel, "Admin");

		expect(axiosGet).toHaveBeenCalledWith("/api/settings/purge", expect.anything());
		expect(wrapper.find('[data-testid="data-purge-admin-only"]').exists()).toBe(false);
	});

	it.each([
		["settings", DataPurgePanel],
		["run history", DataPurgeRunHistoryPanel],
	])("shows a notice and requests nothing on the %s page for a User", async (_name, component) => {
		const wrapper = await render(component, "User");

		expect(axiosGet).not.toHaveBeenCalled();
		expect(wrapper.find('[data-testid="data-purge-admin-only"]').exists()).toBe(true);
		expect(wrapper.findComponent({ name: "PurgeRunHistoryTable" }).exists()).toBe(false);
	});

	it("shows the run history to an Admin", async () => {
		const wrapper = await render(DataPurgeRunHistoryPanel, "Admin");

		expect(wrapper.findComponent({ name: "PurgeRunHistoryTable" }).exists()).toBe(true);
	});
});
