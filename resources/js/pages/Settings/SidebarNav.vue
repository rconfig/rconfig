<script setup>
import { ref, watch, computed } from "vue";
import { useRouter } from "vue-router";
import { useIsAdmin } from "@/composables/useIsAdmin";
import { normalizeSettingsPath } from "@/pages/Settings/settingsNavUtils";
import {
  Collapsible,
  CollapsibleContent,
  CollapsibleTrigger,
} from "@/components/ui/collapsible";
import {
  FileCode2,
  Bug,
  FileText,
  Save,
  BetweenHorizontalStart,
  CircleFadingArrowUp,
  Info,
  CloudUpload,
  CloudDownload,
  ChevronRight,
  ChevronDown,
  Settings,
  ShieldCheck,
  Key,
  Users,
  ArrowDownUp,
  Webhook,
  Trash2,
} from "lucide-vue-next";

const props = defineProps({
  settingsActivePane: String,
});
const router = useRouter();
const isAdmin = useIsAdmin();

// Use localStorage to persist the state of the collapsibles
const systemManagementIsOpen = ref(
  JSON.parse(localStorage.getItem("sidebarSystemManagementIsOpen")) ?? true,
);
const securityAccessIsOpen = ref(
  JSON.parse(localStorage.getItem("sidebarSecurityAccessIsOpen")) ?? true,
);
const dataManagementIsOpen = ref(
  JSON.parse(localStorage.getItem("sidebarDataManagementIsOpen")) ?? true,
);
const monitoringDebuggingIsOpen = ref(
  JSON.parse(localStorage.getItem("sidebarMonitoringDebuggingIsOpen")) ?? true,
);
const infoIsOpen = ref(
  JSON.parse(localStorage.getItem("sidebarInfoIsOpen")) ?? true,
);

// Watch for changes and update localStorage
watch(systemManagementIsOpen, (newVal) => {
  localStorage.setItem("sidebarSystemManagementIsOpen", JSON.stringify(newVal));
});

watch(securityAccessIsOpen, (newVal) => {
  localStorage.setItem("sidebarSecurityAccessIsOpen", JSON.stringify(newVal));
});

watch(dataManagementIsOpen, (newVal) => {
  localStorage.setItem("sidebarDataManagementIsOpen", JSON.stringify(newVal));
});

watch(monitoringDebuggingIsOpen, (newVal) => {
  localStorage.setItem(
    "sidebarMonitoringDebuggingIsOpen",
    JSON.stringify(newVal),
  );
});

watch(infoIsOpen, (newVal) => {
  localStorage.setItem("sidebarInfoIsOpen", JSON.stringify(newVal));
});

// Define menu sections with their items
const sections = computed(() => [
  {
    heading: "System Management",
    openState: systemManagementIsOpen,
    items: [
      ...(isAdmin.value
        ? [
            {
              title: "System",
              href: "/settings/system",
              icon: Settings,
            },
          ]
        : []),
      {
        title: "Update",
        href: "/settings/update",
        icon: CloudDownload,
      },
      {
        title: "Upgrade",
        href: "/settings/upgrade",
        icon: CloudUpload,
      },
    ],
  },
  {
    heading: "Security & Access",
    openState: securityAccessIsOpen,
    items: [
      ...(isAdmin.value
        ? [
            {
              title: "Security Center",
              href: "/settings/security",
              icon: ShieldCheck,
            },
          ]
        : []),
      {
        title: "Device Credentials",
        href: "/settings/credentials",
        icon: Key,
      },
      {
        title: "REST API",
        href: "/settings/restapi",
        icon: Webhook,
      },
    ],
  },
  {
    heading: "Data Management",
    openState: dataManagementIsOpen,
    items: [
      {
        title: "Data Migration",
        href: "/settings/data-migration",
        icon: BetweenHorizontalStart,
      },
      {
        title: "Import / Export",
        href: "/settings/import-export",
        icon: ArrowDownUp,
      },
      ...(isAdmin.value
        ? [
            {
              title: "Data Purge",
              href: "/settings/data-purge",
              icon: Trash2,
            },
          ]
        : []),
    ],
  },
  {
    heading: "Monitoring & Debugging",
    openState: monitoringDebuggingIsOpen,
    items: [
      {
        title: "Logging & Debugging",
        href: "/settings/debugging",
        icon: Bug,
      },
      {
        title: "Application Logs",
        href: "/settings/logs",
        icon: FileText,
      },
      ...(isAdmin.value
        ? [
            {
              title: "Scheduled Tasks",
              href: "/settings/scheduled-tasks",
              icon: FileCode2,
            },
          ]
        : []),
    ],
  },
  {
    heading: "Info",
    openState: infoIsOpen,
    items: [
      {
        title: "About",
        href: "/settings/about",
        icon: Info,
      },
    ],
  },
]);

const emit = defineEmits(["nav"]);

function navTo(href) {
  emit("nav", href);
  // Also update the router to maintain consistency between URL and component
  router.push(href);
}
</script>

<template>
	<nav class="flex flex-col space-y-2">
		<div
			v-for="section in sections"
			:key="section.heading"
			class="space-y-1"
		>
			<!-- Section with Collapsible -->
			<Collapsible
				v-model:open="section.openState.value"
				class="w-full"
			>
				<div class="flex items-center justify-between">
					<CollapsibleTrigger as-child>
						<div class="flex items-center w-full">
							<Button
								variant="ghost"
								size="sm"
								class="w-full pl-0 pr-4"
							>
								<div class="flex items-center w-full cursor-pointer">
									<ChevronRight
										v-if="!section.openState.value"
										size="18"
										class="text-rcgray-500"
									/>
									<ChevronDown
										v-if="section.openState.value"
										size="18"
										class="text-rcgray-500"
									/>
									<div
										class="ml-2 text-left"
										style="color: rgb(134, 136, 141)"
									>
										<span>{{ section.heading }}</span>
									</div>
								</div>
							</Button>
						</div>
					</CollapsibleTrigger>
				</div>

				<CollapsibleContent>
					<div>
						<Button
							v-for="item in section.items"
							:key="item.title"
							variant="ghost"
							:class="[
								normalizeSettingsPath(settingsActivePane) === item.href
									? 'bg-rcgray-600'
									: 'text-rcgray-300',
								'inline-flex items-center justify-start w-full px-4 py-2 text-sm font-medium text-left rounded-md focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring disabled:pointer-events-none disabled:opacity-50 hover:text-accent-foreground hover:bg-rcgray-800 h-auto min-h-[2.25rem] whitespace-normal',
							]"
							@click="navTo(item.href)"
						>
							<component
								:is="item.icon"
								class="w-4 h-4 mr-2 shrink-0"
							/>
							{{ item.title }}
						</Button>
					</div>
				</CollapsibleContent>
			</Collapsible>
		</div>
	</nav>
</template>
