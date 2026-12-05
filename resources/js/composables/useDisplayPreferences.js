import { reactive } from "vue";

/**
 * The logged-in user's date, time and locale display preferences, shared by
 * every formatter in the app. It is reactive, so saving the profile's Time &
 * Locale form re-renders dates everywhere without a page reload (#410).
 *
 * @type {{ locale: string|undefined, datestyle: string|undefined, timestyle: string|undefined }}
 */
export const displayPreferences = reactive({
	locale: undefined,
	datestyle: undefined,
	timestyle: undefined,
});

/**
 * Merge new values into the shared preferences. Keys that are missing or
 * empty are ignored, so a partial update cannot clear a saved preference.
 *
 * @param {{ locale?: string|null, datestyle?: string|null, timestyle?: string|null }} preferences
 */
export function setDisplayPreferences(preferences = {}) {
	for (const key of ["locale", "datestyle", "timestyle"]) {
		const value = preferences[key];

		if (value !== undefined && value !== null && value !== "") {
			displayPreferences[key] = String(value);
		}
	}
}

/**
 * Seed the shared preferences from the user-* meta tags written by
 * resources/views/includes/head.blade.php.
 *
 * @param {Document} doc
 */
export function loadDisplayPreferencesFromMeta(doc = document) {
	const read = (name) => doc.querySelector(`meta[name='${name}']`)?.getAttribute("content");

	setDisplayPreferences({
		locale: read("user-locale"),
		datestyle: read("user-datestyle"),
		timestyle: read("user-timestyle"),
	});
}
