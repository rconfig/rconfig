import { mount } from "@vue/test-utils";
import { describe, expect, it } from "vitest";
import LoggingDebuggingPanel from "../LoggingDebuggingPanel.vue";

/**
 * On a server, artisan must run as the web user. The page config supplies the
 * full command, so no page may spell out "php artisan" itself. Docker runs it
 * as root by design.
 */
const pages = import.meta.glob("../../../**/*.vue", { eager: true, query: "?raw", import: "default" }) as Record<string, string>;

// Pro leftovers that no Core page turns on. Their commands do not exist in Core.
const unused = ["rconfig:send-snippet", "rconfig:policy-definition-validation"];

describe("commands shown to the operator", () => {
	it("never shows a bare php artisan or composer install", () => {
		expect(Object.keys(pages).length).toBeGreaterThan(50);

		const bare = Object.entries(pages).flatMap(([path, source]) =>
			source
				.split("\n")
				.filter((line) => /php artisan [a-z]|composer install/.test(line.replace(/docker compose exec app php artisan/g, "")))
				.filter((line) => !unused.some((command) => line.includes(command)))
				.map((line) => `${path}: ${line.trim()}`),
		);

		expect(bare).toEqual([]);
	});

	it("shows the web user command and the real app folder in the debugging steps", () => {
		const text = mount(LoggingDebuggingPanel, {
			global: {
				provide: { formatters: {}, appDirPath: "/srv/rconfig", artisanCommand: "cd /srv/rconfig && sudo -u apache php artisan" },
				stubs: { RcIcon: true },
				directives: { highlightjs: {} },
			},
		}).text();

		expect(text).toContain("cd /srv/rconfig && sudo -u apache php artisan rconfig:clear-all");
		expect(text).not.toContain("/current");
	});

	it("tells server installs to upgrade with update.sh", () => {
		const source = Object.entries(pages).find(([path]) => path.endsWith("/UpdatePanel.vue"))?.[1];

		expect(source).toContain("sudo ./update.sh");
		expect(source).not.toContain('"git pull"');
	});
});
