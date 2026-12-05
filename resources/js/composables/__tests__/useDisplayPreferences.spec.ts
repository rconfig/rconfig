import { beforeEach, describe, expect, it } from "vitest";

// @ts-ignore: composable is JS, no type declarations
import { displayPreferences, setDisplayPreferences, loadDisplayPreferencesFromMeta } from "../useDisplayPreferences";

function reset() {
	displayPreferences.locale = undefined;
	displayPreferences.datestyle = undefined;
	displayPreferences.timestyle = undefined;
}

describe("useDisplayPreferences (#410)", () => {
	beforeEach(() => {
		reset();
		document.head.innerHTML = "";
	});

	it("reads the user preferences from the meta tags", () => {
		document.head.innerHTML = `
			<meta name="user-locale" content="en_GB">
			<meta name="user-datestyle" content="DD/MM/YYYY">
			<meta name="user-timestyle" content="12">`;

		loadDisplayPreferencesFromMeta();

		expect({ ...displayPreferences }).toEqual({ locale: "en_GB", datestyle: "DD/MM/YYYY", timestyle: "12" });
	});

	it("leaves preferences unset when the meta tags are missing or empty", () => {
		document.head.innerHTML = `<meta name="user-locale" content="">`;

		loadDisplayPreferencesFromMeta();

		expect({ ...displayPreferences }).toEqual({ locale: undefined, datestyle: undefined, timestyle: undefined });
	});

	it("a partial update keeps the other preferences", () => {
		setDisplayPreferences({ locale: "en_GB", datestyle: "DD/MM/YYYY", timestyle: "12" });

		setDisplayPreferences({ datestyle: "YYYY-MM-DD", locale: null, timestyle: "" });

		expect({ ...displayPreferences }).toEqual({ locale: "en_GB", datestyle: "YYYY-MM-DD", timestyle: "12" });
	});
});
