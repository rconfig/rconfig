import { beforeEach, describe, expect, it, vi } from "vitest";
import { flushPromises, shallowMount } from "@vue/test-utils";

/**
 * Security Center is Admin only. The server enforces it. For any other account the
 * page must show a notice and make no request.
 */

const { axiosGet } = vi.hoisted(() => ({ axiosGet: vi.fn() }));
vi.mock("axios", () => ({ default: { get: axiosGet } }));

// @ts-ignore — SFC, no type declarations
import SecurityReviewPanel from "../SecurityReviewPanel.vue";

async function mountPanel(userRole?: string) {
	const wrapper = shallowMount(SecurityReviewPanel, {
		global: {
			renderStubDefaultSlot: true,
			config: { globalProperties: (userRole === undefined ? {} : { $userRole: userRole }) as any },
		},
	});
	await flushPromises();

	return wrapper;
}

describe("SecurityReviewPanel", () => {
	beforeEach(() => {
		axiosGet.mockReset();
		axiosGet.mockResolvedValue({ data: { report: null, run: null, notify: true, schedule: { time: "04:15" } } });
	});

	it.each(["Admin", "admin"])("loads the report for the role %s", async (role) => {
		const wrapper = await mountPanel(role);

		expect(axiosGet).toHaveBeenCalledWith("/api/settings/security-review");
		expect(wrapper.find('[data-testid="security-review-panel"]').exists()).toBe(true);
		expect(wrapper.find('[data-testid="security-admin-only"]').exists()).toBe(false);
	});

	it.each(["User", undefined])("shows the notice and requests nothing for the role %s", async (role) => {
		const wrapper = await mountPanel(role);

		expect(axiosGet).not.toHaveBeenCalled();
		expect(wrapper.find('[data-testid="security-review-panel"]').exists()).toBe(false);
		expect(wrapper.find('[data-testid="security-admin-only"]').exists()).toBe(true);
	});
});
