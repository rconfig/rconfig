import { beforeEach, describe, expect, it, vi } from "vitest";
import { nextTick } from "vue";

const toastSuccess = vi.fn();
const toastError = vi.fn();

vi.mock("@/composables/useToaster", () => ({
	useToaster: () => ({ toastSuccess, toastError }),
}));

// @ts-ignore: composable is JS, no type declarations
import { useTimeLocalePreferences } from "../useTimeLocalePreferences";
// @ts-ignore: composable is JS, no type declarations
import { displayPreferences } from "@/composables/useDisplayPreferences";

const post = vi.fn();

/** Let the watchers run and the awaited post settle. */
async function flush() {
	await nextTick();
	await Promise.resolve();
	await nextTick();
}

describe("useTimeLocalePreferences (#410)", () => {
	beforeEach(() => {
		post.mockReset().mockResolvedValue({ data: { status: "success" } });
		toastSuccess.mockClear();
		toastError.mockClear();
		// The SPA exposes axios as a global (resources/js/appimports/bootstrap.js).
		(globalThis as any).axios = { post };
	});

	it("starts the form from the saved profile, not hard-coded defaults", () => {
		const { preferences, selectedLocale } = useTimeLocalePreferences("7", {
			locale: "en_GB",
			datestyle: "DD/MM/YYYY",
			timestyle: "12",
		});

		expect(preferences.value.dateFormat).toBe("DD/MM/YYYY");
		expect(preferences.value.timeFormat).toBe("12");
		expect(preferences.value.locale).toBe("en_GB");
		expect(selectedLocale.value).toBe("en_GB");
	});

	it("falls back to defaults for values no dropdown offers", () => {
		const { preferences, selectedLocale } = useTimeLocalePreferences("7", {
			locale: "xx_YY",
			datestyle: "short",
			timestyle: "short",
		});

		expect(preferences.value.dateFormat).toBe("MM/DD/YYYY");
		expect(preferences.value.timeFormat).toBe("24");
		expect(preferences.value.locale).toBe("en_US");
		expect(selectedLocale.value).toBe("en_US");
	});

	it("falls back to defaults when the user has no preferences", () => {
		const { preferences } = useTimeLocalePreferences("7", undefined);

		expect(preferences.value).toMatchObject({ dateFormat: "MM/DD/YYYY", timeFormat: "24", locale: "en_US" });
	});

	it("does not save just because the form opened", async () => {
		useTimeLocalePreferences("7", { locale: "en_GB", datestyle: "DD/MM/YYYY", timestyle: "12" });

		await flush();

		expect(post).not.toHaveBeenCalled();
	});

	it("keeps the saved locale and time format when only the date format changes", async () => {
		const { preferences } = useTimeLocalePreferences("7", {
			locale: "en_GB",
			datestyle: "DD/MM/YYYY",
			timestyle: "12",
		});

		preferences.value.dateFormat = "YYYY-MM-DD";
		await flush();

		expect(post).toHaveBeenCalledTimes(1);
		expect(post).toHaveBeenCalledWith("/api/user/7/setLocale", {
			datestyle: "YYYY-MM-DD",
			timestyle: "12",
			locale: "en_GB",
		});
		expect(toastSuccess).toHaveBeenCalledTimes(1);
	});

	it("updates the app-wide date preferences after a successful save", async () => {
		displayPreferences.locale = "en_GB";
		displayPreferences.datestyle = "DD/MM/YYYY";
		displayPreferences.timestyle = "12";
		const { preferences } = useTimeLocalePreferences("7", { locale: "en_GB", datestyle: "DD/MM/YYYY", timestyle: "12" });

		preferences.value.dateFormat = "YYYY-MM-DD";
		preferences.value.timeFormat = "24";
		await flush();

		expect({ ...displayPreferences }).toEqual({ locale: "en_GB", datestyle: "YYYY-MM-DD", timestyle: "24" });
	});

	it("leaves the app-wide date preferences alone when the save fails", async () => {
		displayPreferences.datestyle = "DD/MM/YYYY";
		post.mockRejectedValueOnce(new Error("network"));
		const { preferences } = useTimeLocalePreferences("7", { locale: "en_GB", datestyle: "DD/MM/YYYY", timestyle: "12" });

		preferences.value.dateFormat = "YYYY-MM-DD";
		await flush();

		expect(displayPreferences.datestyle).toBe("DD/MM/YYYY");
	});

	it("saves a locale change once", async () => {
		const { selectedLocale, preferences } = useTimeLocalePreferences("7", {
			locale: "en_GB",
			datestyle: "DD/MM/YYYY",
			timestyle: "12",
		});

		selectedLocale.value = "fr_FR";
		await flush();

		expect(preferences.value.locale).toBe("fr_FR");
		expect(post).toHaveBeenCalledTimes(1);
		expect(post).toHaveBeenCalledWith("/api/user/7/setLocale", {
			datestyle: "DD/MM/YYYY",
			timestyle: "12",
			locale: "fr_FR",
		});
	});

	it("shows the server's message when saving fails", async () => {
		post.mockRejectedValueOnce({ response: { data: { message: "The datestyle field is invalid." } } });
		const { preferences, isSaving } = useTimeLocalePreferences("7", { locale: "en_GB", datestyle: "DD/MM/YYYY", timestyle: "12" });

		preferences.value.timeFormat = "24";
		await flush();

		expect(toastError).toHaveBeenCalledWith("Update Failed", "The datestyle field is invalid.");
		expect(isSaving.value).toBe(false);
	});
});
