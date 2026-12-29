import axios from "axios";
import { ref, computed, onMounted, watch } from "vue";
import { useToaster } from "@/composables/useToaster"; // Import the composable
import { useIsAdmin } from "@/composables/useIsAdmin";
import SystemSettingsPanel from "@/pages/Settings/Panels/SystemSettingsPanel.vue";
import CredentialsPanel from "@/pages/Settings/Panels/CredentialsPanel.vue";
import SecurityReviewPanel from "@/pages/Settings/Panels/SecurityReview/SecurityReviewPanel.vue";
import DataMigrationPanel from "@/pages/Settings/Panels/DataMigrationPanel.vue";
import DataPurgePanel from "@/pages/Settings/Panels/DataPurgePanel.vue";
import DataPurgeRunHistoryPanel from "@/pages/Settings/Panels/DataPurgeRunHistoryPanel.vue";
import ImportExportPanel from "@/pages/Settings/Panels/ImportExportPanel.vue";
import LoggingDebuggingPanel from "@/pages/Settings/Panels/LoggingDebuggingPanel.vue";
import ScheduledTasksTable from "@/pages/Settings/Panels/ScheduledTasksTable.vue";
import AboutPanel from "@/pages/Settings/Panels/AboutPanel.vue";
import LogsPanel from "@/pages/Settings/Panels/LogsPanel.vue";
import UpgradePanel from "@/pages/Settings/Panels/UpgradePanel.vue";
import UpdatePanel from "@/pages/Settings/Panels/UpdatePanel.vue";
import RestApiPanel from "@/pages/Settings/Panels/RestApiPanel.vue";
import { useRoute } from "vue-router"; // Import the useRoute from Vue Router

/** Panes that only show an "Admin account required" notice to other accounts. */
const adminOnlyPanes = [
  "/settings/system",
  "/settings/security",
  "/settings/data-purge",
  "/settings/data-purge/run-history",
  "/settings/scheduled-tasks",
];

export function useSettings() {
  const isAdmin = useIsAdmin();
  const settingsActivePane = ref(null);
  const route = useRoute();
  const path = ref(route.path);

  const formComponents = {
    "/settings/system": SystemSettingsPanel,
    "/settings/credentials": CredentialsPanel,
    "/settings/debugging": LoggingDebuggingPanel,
    "/settings/data-migration": DataMigrationPanel,
    "/settings/data-purge": DataPurgePanel,
    "/settings/data-purge/run-history": DataPurgeRunHistoryPanel,
    "/settings/import-export": ImportExportPanel,
    "/settings/security": SecurityReviewPanel,
    "/settings/restapi": RestApiPanel,
    "/settings/about": AboutPanel,
    "/settings/logs": LogsPanel,
    "/settings/scheduled-tasks": ScheduledTasksTable,
    "/settings/upgrade": UpgradePanel,
    "/settings/update": UpdatePanel,
  };

  function setForm(e) {
    settingsActivePane.value = e;

    // Store the selected form in localStorage
    localStorage.setItem("settingsActivePane", e);
  }

  // Define the mapping between `settingsActivePane` value and the component to render.
  const settingsActivePaneComponent = computed(() => {
    return formComponents[settingsActivePane.value] || null;
  });

  onMounted(() => {
    setComponent();
  });

  // Follow navigation between settings pages that share one route, such as data purge and its run history.
  watch(
    () => route.path,
    (newPath) => {
      if (Object.keys(formComponents).includes(newPath)) {
        settingsActivePane.value = newPath;
      }
    },
  );

  function setComponent() {
    // if the path is specific, load the component
    if (Object.keys(formComponents).includes(route.path)) {
      settingsActivePane.value = route.path;
      return;
    }

    // if the path is not specific, load the users last active pane
    const LastUserActivePane = localStorage.getItem("settingsActivePane");

    if (!isAdmin.value && (!LastUserActivePane || adminOnlyPanes.includes(LastUserActivePane))) {
      settingsActivePane.value = "/settings/about";
    } else {
      settingsActivePane.value = LastUserActivePane || "/settings/system";
    }
  }

  return {
    settingsActivePane,
    setForm,
    formComponents,
    settingsActivePaneComponent,
  };
}
