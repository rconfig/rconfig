import { ref, watch } from "vue";
import { useToaster } from "@/composables/useToaster";
import { setDisplayPreferences } from "@/composables/useDisplayPreferences";
import localeOptions from "./locale/locales.json"; // renamed to avoid conflict

export const DATE_FORMATS = ["MM/DD/YYYY", "DD/MM/YYYY", "YYYY-MM-DD"];
export const TIME_FORMATS = ["12", "24"];

const DEFAULT_DATE_FORMAT = "MM/DD/YYYY";
const DEFAULT_TIME_FORMAT = "24";
const DEFAULT_LOCALE = "en_US";

/**
 * Return the value when it is one of the allowed options, otherwise the fallback.
 * Users created before the profile form existed carry the column default 'short',
 * which no dropdown offers, so it must not reach the form.
 */
function pick(value, allowed, fallback) {
	const normalised = value === null || value === undefined ? "" : String(value);

	return allowed.includes(normalised) ? normalised : fallback;
}

export function useTimeLocalePreferences(profileUserId, user) {
	const isSaving = ref(false); // Reactive state for saving status
	const locales = ref(localeOptions); // now using renamed constant
	const { toastSuccess, toastError } = useToaster();

	// Hydrate from the user record so the form reflects what's actually saved (#410).
	const preferences = ref({
		timezone: user?.timezone ?? "UTC",
		dateFormat: pick(user?.datestyle, DATE_FORMATS, DEFAULT_DATE_FORMAT),
		timeFormat: pick(user?.timestyle, TIME_FORMATS, DEFAULT_TIME_FORMAT),
		locale: pick(user?.locale, Object.keys(localeOptions), DEFAULT_LOCALE),
	});

	const selectedLocale = ref(preferences.value.locale);

	// The preferences watcher below does the save, so this only syncs the value.
	watch(selectedLocale, (newLocale) => {
		if (preferences.value.locale !== newLocale) {
			preferences.value.locale = newLocale;
		}
	});

	watch(
		preferences,
		() => {
			savePreferences();
		},
		{ deep: true }
	);

	async function savePreferences() {
		isSaving.value = true; // Set saving state to true
		try {
			await axios.post(`/api/user/${profileUserId}/setLocale`, {
				datestyle: preferences.value.dateFormat,
				timestyle: preferences.value.timeFormat,
				locale: preferences.value.locale,
			});

			// Re-render dates across the app with the new preferences.
			setDisplayPreferences({
				locale: preferences.value.locale,
				datestyle: preferences.value.dateFormat,
				timestyle: preferences.value.timeFormat,
			});

			toastSuccess("Preferences Updated", "Your time and locale preferences have been saved.");
		} catch (error) {
			let errorMessage = "Failed to update preferences";

			if (error.response?.data?.message) {
				errorMessage = error.response.data.message;
			}

			toastError("Update Failed", errorMessage);
		} finally {
			isSaving.value = false; // Reset saving state
		}
	}

	function setSaving(value) {
		isSaving.value = value;
	}

	return {
		preferences,
		locales,
		savePreferences,
		selectedLocale,
		setSaving,
		isSaving,
	};
}
