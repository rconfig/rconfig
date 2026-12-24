import { describe, expect, it } from "vitest";

/**
 * The guide shows the apitoken header only.
 */
const pages = import.meta.glob("../Components/RestApiDocs/*.vue", {
	eager: true,
	query: "?raw",
	import: "default",
}) as Record<string, string>;

describe("REST API guide", () => {
	it("finds the guide pages", () => {
		expect(Object.keys(pages).length).toBeGreaterThan(10);
	});

	it.each(Object.entries(pages))("%s shows the token in the header only", (_path, source) => {
		expect(source).not.toMatch(/apitoken=/);
		expect(source).not.toMatch(/URL parameter|query parameter or in the header|header or query string/);
	});
});
