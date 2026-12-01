import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { defineComponent } from "vue";
import { mount } from "@vue/test-utils";
import { createPinia, setActivePinia } from "pinia";
import axios from "axios";
import { useDialogStore } from "@/stores/dialogActions";
import VendorAddEditDialog from "@/pages/Inventory/Vendors/VendorAddEditDialog.vue";
import DeviceModelAddDialog from "@/pages/Shared/FormFields/DeviceModelAddDialog.vue";
import CommandGroupAddEditDialog from "@/pages/Inventory/CommandGroups/CommandGroupAddEditDialog.vue";
import CredentialsAddEditDialog from "@/pages/Settings/Panels/Components/CredentialsAddEditDialog.vue";
import { NESTED_ADD_DIALOGS, useAddEditDevices } from "@/pages/Inventory/Devices/useAddEditDevices";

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
 * These dialogs stay mounted inside the device form's pickers. Ctrl+Enter on the
 * device form must not also submit them (#402).
 */
const dialogs = [
	{ name: "VendorAddEditDialog", component: VendorAddEditDialog, dialogName: "DialogNewVendor", endpoint: "/api/vendors" },
	{ name: "DeviceModelAddDialog", component: DeviceModelAddDialog, dialogName: "DialogDeviceModelAdd", endpoint: "/api/add-device-model" },
	{ name: "CommandGroupAddEditDialog", component: CommandGroupAddEditDialog, dialogName: "DialogNewCommandGroups", endpoint: "/api/categories" },
	{ name: "CredentialsAddEditDialog", component: CredentialsAddEditDialog, dialogName: "DialogNewCred", endpoint: "/api/settings/credentials" },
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

it("lists every nested add dialog covered above", () => {
	expect([...NESTED_ADD_DIALOGS].sort()).toEqual(dialogs.map((dialog) => dialog.dialogName).sort());
});

/**
 * With a nested add dialog open over the device form, Ctrl+Enter belongs to that
 * dialog, so the device form must not save as well.
 */
describe("device form Ctrl+Enter shortcut", () => {
	let pinia;
	let wrapper;

	beforeEach(() => {
		pinia = createPinia();
		setActivePinia(pinia);
		vi.clearAllMocks();
		const DeviceFormHost = defineComponent({
			setup() {
				useAddEditDevices(0, vi.fn(), false);

				return () => null;
			},
		});
		wrapper = mount(DeviceFormHost, { global: { plugins: [pinia] } });
		useDialogStore().openDialog("DialogNewDevice");
	});

	afterEach(() => {
		wrapper.unmount();
	});

	it("saves the device when no nested dialog is open", () => {
		pressCtrlEnter();

		expect(axios.post).toHaveBeenCalledTimes(1);
		expect(axios.post.mock.calls[0][0]).toBe("/api/devices");
	});

	it.each(NESTED_ADD_DIALOGS)("does not save the device while %s is open", (dialogName) => {
		useDialogStore().openDialog(dialogName);

		pressCtrlEnter();

		expect(axios.post).not.toHaveBeenCalled();
	});
});
