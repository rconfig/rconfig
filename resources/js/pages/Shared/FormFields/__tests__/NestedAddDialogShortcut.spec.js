import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { mount } from "@vue/test-utils";
import { createPinia, setActivePinia } from "pinia";
import axios from "axios";
import { useDialogStore } from "@/stores/dialogActions";
import VendorAddEditDialog from "@/pages/Inventory/Vendors/VendorAddEditDialog.vue";
import DeviceModelAddDialog from "@/pages/Shared/FormFields/DeviceModelAddDialog.vue";

vi.mock("axios", () => ({
	default: {
		get: vi.fn(() => Promise.resolve({ data: {} })),
		post: vi.fn(() => Promise.resolve({ data: {} })),
		patch: vi.fn(() => Promise.resolve({ data: {} })),
	},
}));

vi.mock("@/composables/useToaster", () => ({
	useToaster: () => ({ toastSuccess: vi.fn(), toastError: vi.fn() }),
}));

/**
 * Both dialogs stay mounted inside the device form's vendor and model pickers.
 * Ctrl+Enter on the device form must not also submit them (#402).
 */
const dialogs = [
	{ name: "VendorAddEditDialog", component: VendorAddEditDialog, dialogName: "DialogNewVendor", endpoint: "/api/vendors" },
	{ name: "DeviceModelAddDialog", component: DeviceModelAddDialog, dialogName: "DialogDeviceModelAdd", endpoint: "/api/add-device-model" },
];

function pressCtrlEnter() {
	window.dispatchEvent(new KeyboardEvent("keydown", { key: "Enter", ctrlKey: true }));
}

describe.each(dialogs)("$name Ctrl+Enter shortcut", ({ component, dialogName, endpoint }) => {
	let pinia;
	let wrapper;

	beforeEach(() => {
		pinia = createPinia();
		setActivePinia(pinia);
		vi.clearAllMocks();
		wrapper = mount(component, {
			props: { editId: 0 },
			global: { plugins: [pinia], stubs: { Dialog: true, RcIcon: true, Plus: true } },
		});
	});

	afterEach(() => {
		wrapper.unmount();
	});

	it("does not save while the dialog is closed", () => {
		pressCtrlEnter();

		expect(axios.post).not.toHaveBeenCalled();
	});

	it("saves when the dialog is open", () => {
		useDialogStore().openDialog(dialogName);

		pressCtrlEnter();

		expect(axios.post).toHaveBeenCalledTimes(1);
		expect(axios.post.mock.calls[0][0]).toContain(endpoint);
	});
});
