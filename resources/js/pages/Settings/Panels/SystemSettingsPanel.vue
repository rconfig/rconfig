<script setup>
import SystemSettingsFormBanner from '@/pages/Settings/Panels/Components/SystemSettingsFormBanner.vue';
import SystemSettingsFormTimezone from '@/pages/Settings/Panels/Components/SystemSettingsFormTimezone.vue';
import SystemSettingsFormEmail from '@/pages/Settings/Panels/Components/SystemSettingsFormEmail.vue';
import { Alert, AlertDescription, AlertTitle } from "@/components/ui/alert";
import { useIsAdmin } from "@/composables/useIsAdmin";

/** Admin only. The server enforces this; here we avoid requests that would return 403. */
const isAdmin = useIsAdmin();
</script>

<template>
	<Alert
		v-if="!isAdmin"
		data-testid="system-settings-admin-only"
	>
		<AlertTitle>Admin account required</AlertTitle>
		<AlertDescription>
			Only Admin accounts can open these settings.
		</AlertDescription>
	</Alert>
	<div v-else class="flex justify-center w-full">
		<div class="flex flex-col items-center w-full gap-4 xl:w-3/4 w-full">
			<SystemSettingsFormTimezone />
			<SystemSettingsFormBanner />
			<SystemSettingsFormEmail />
		</div>
	</div>
</template>
