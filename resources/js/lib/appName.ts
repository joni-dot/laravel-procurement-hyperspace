/**
 * The product's name as the frontend was built with it. Pages get the running app's name as the shared
 * `name`; this stands in where there is none (error pages without shared data, the browser tab title).
 * The production image builds without VITE_APP_NAME, so the product's own name is the fallback.
 */
export const builtInAppName: string =
    import.meta.env.VITE_APP_NAME || 'Procurement Hyperspace';
