import { beforeEach, describe, expect, it, vi } from "vitest";
import { flushPromises, mount, shallowMount } from "@vue/test-utils";
import { defineComponent, h } from "vue";

/**
 * Install wide settings are Admin only. The server enforces it. Other accounts get no
 * link to the pages, and the pages show a notice and make no request.
 */

const { axiosGet, route } = vi.hoisted(() => ({ axiosGet: vi.fn(), route: { path: "/settings" } }));
vi.mock("axios", () => ({ default: { get: axiosGet, patch: vi.fn() } }));
vi.mock("vue-router", () => ({ useRouter: () => ({ push: vi.fn() }), useRoute: () => route }));
vi.mock("monaco-editor", () => ({}));
vi.mock("monaco-editor/editor", () => ({}));
vi.mock("@/composables/codeEditorFunctions", () => ({
	default: () => ({
		checkDarkModeIsSet: () => false,
		checkLineNumbersIsSet: () => false,
		checkMiniMapIsSet: () => false,
		initEditor: () => ({ dispose: vi.fn(), setValue: vi.fn(), getValue: () => "" }),
	}),
}));

// @ts-ignore — SFC, no type declarations
import SidebarNav from "../SidebarNav.vue";
// @ts-ignore — SFC, no type declarations
import SidebarDropdownNav from "../SidebarDropdownNav.vue";
// @ts-ignore — SFC, no type declarations
import SystemSettingsPanel from "../Panels/SystemSettingsPanel.vue";
// @ts-ignore — SFC, no type declarations
import ScheduledTasksTable from "../Panels/ScheduledTasksTable.vue";
// @ts-ignore — SFC, no type declarations
import CompareOptions from "@/pages/Configs/CompareOptions.vue";
// @ts-ignore — SFC, no type declarations
import CommandOptions from "@/pages/Inventory/Commands/CommandOptions.vue";
// @ts-ignore — no type declarations
import { useSettings } from "../useSettings";

function options(userRole: string | undefined, props = {}) {
	return {
		props,
		global: {
			renderStubDefaultSlot: true,
			provide: { formatters: {}, rconfigDocsUrl: "" },
			stubs: { Button: { template: "<button><slot /></button>" }, RcIcon: true },
			config: { globalProperties: { $rconfigDocsUrl: "", ...(userRole === undefined ? {} : { $userRole: userRole }) } as any },
		},
	};
}

beforeEach(() => {
	vi.useRealTimers();
	axiosGet.mockReset();
	axiosGet.mockResolvedValue({ data: { success: true, scheduled_tasks: [] } });
	localStorage.clear();
});

describe.each([
	["SidebarNav", SidebarNav, { settingsActivePane: "/settings/about" }],
	["SidebarDropdownNav", SidebarDropdownNav, {}],
])("the links in %s", (_name, component, props) => {
	const titles = (role?: string) =>
		(shallowMount(component as any, options(role, props)).vm as any).sections.flatMap((s: any) => s.items.map((i: any) => i.title));

	it("offers System and Scheduled Tasks to an Admin", () => {
		expect(titles("Admin")).toEqual(expect.arrayContaining(["System", "Scheduled Tasks", "Device Credentials"]));
	});

	it.each(["User", undefined])("hides them from the role %s and keeps Device Credentials", (role) => {
		expect(titles(role)).toContain("Device Credentials");
		expect(titles(role)).not.toContain("System");
		expect(titles(role)).not.toContain("Scheduled Tasks");
	});
});

describe.each([
	["System", SystemSettingsPanel, "system-settings-admin-only"],
	["Scheduled Tasks", ScheduledTasksTable, "scheduled-tasks-admin-only"],
	["config Compare Options", CompareOptions, "compare-options-admin-only"],
	["command Compare Options", CommandOptions, "compare-options-admin-only"],
])("the %s page", (_name, component, testId) => {
	it("shows a notice and requests nothing for a User", async () => {
		vi.useFakeTimers();
		const wrapper = shallowMount(component as any, options("User"));
		await vi.advanceTimersByTimeAsync(500);

		expect(wrapper.find(`[data-testid="${testId}"]`).exists()).toBe(true);
		expect(axiosGet).not.toHaveBeenCalled();
	});

	it("shows no notice to an Admin", async () => {
		const wrapper = shallowMount(component as any, options("Admin"));
		await flushPromises();

		expect(wrapper.find(`[data-testid="${testId}"]`).exists()).toBe(false);
	});
});

describe("the page opened by /settings", () => {
	const pane = (role: string) => {
		let active: any;
		mount(
			defineComponent({
				setup() {
					active = useSettings().settingsActivePane;
					return () => h("div");
				},
			}),
			options(role),
		);
		return active.value;
	};

	it("is System for an Admin and About for a User", () => {
		expect(pane("Admin")).toBe("/settings/system");
		expect(pane("User")).toBe("/settings/about");
	});

	it("skips a stored Admin only page for a User, and keeps any other", () => {
		localStorage.setItem("settingsActivePane", "/settings/scheduled-tasks");
		expect(pane("User")).toBe("/settings/about");
		expect(pane("Admin")).toBe("/settings/scheduled-tasks");

		localStorage.setItem("settingsActivePane", "/settings/credentials");
		expect(pane("User")).toBe("/settings/credentials");
	});
});
