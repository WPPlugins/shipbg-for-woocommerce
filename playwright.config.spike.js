const { defineConfig } = require("@playwright/test");
const devConfig = require("./playwright.config");

const browserProject = devConfig.projects.find(
	(project) => project.name === "parallel",
);

if (!browserProject) {
	throw new Error("The shared Playwright browser project is missing.");
}

/**
 * Deliberate, destructive live-carrier spike profile.
 *
 * Kept outside the standard parallel/stateful projects so `npm run test:e2e`
 * never creates carrier waybills. Run explicitly with one worker; every
 * successful create is cancelled by the spec.
 */
module.exports = defineConfig({
	...devConfig,
	retries: 0,
	workers: 1,
	use: {
		...devConfig.use,
		actionTimeout: 30000,
	},
	projects: [
		{
			...browserProject,
			name: "spike",
			fullyParallel: false,
			testMatch: ["**/19-international-carrier-spike.spec.ts"],
		},
	],
});
