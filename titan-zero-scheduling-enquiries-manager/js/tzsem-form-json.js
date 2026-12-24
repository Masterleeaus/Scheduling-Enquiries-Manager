/* Scheduling & Enquiries Manager form model snapshot. GPL-2.0-only.
 * Uses native JSON.stringify; no custom JSON escaping or serialization.
 * The builder stores constructor-prototype defaults alongside instance edits.
 */
(function ($) {
    "use strict";
    function snapshot(value, parents) {
        if (value === null || typeof value === "string" || typeof value === "boolean") return value;
        if (typeof value === "number" && Number.isFinite(value)) return value;
        if (typeof value !== "object" || parents.has(value)) throw new TypeError("Invalid form data");
        parents.add(value);
        try {
            if (Array.isArray(value)) {
                const result = [];
                for (let index = 0; index < value.length; index++) {
                    const entry = Object.getOwnPropertyDescriptor(value, String(index));
                    if (!entry || !Object.prototype.hasOwnProperty.call(entry, "value")) throw new TypeError("Invalid form array");
                    result.push(snapshot(entry.value, parents));
                }
                // Native JSON preserves array ordering; do not serialize custom array properties.
                Object.setPrototypeOf(result, null);
                return result;
            }
            // Retain only enumerable data from the instance and its control prototypes.
            // Standard Object.prototype is not a form model; inherited pollution is ignored.
            const result = Object.create(null);
            const seen = new Set();
            for (let model = value; model && model !== Object.prototype; model = Object.getPrototypeOf(model)) {
                for (const key of Object.getOwnPropertyNames(model)) {
                    if (seen.has(key)) continue;
                    seen.add(key);
                    const entry = Object.getOwnPropertyDescriptor(model, key);
                    if (!entry.enumerable) continue;
                    if (key === "__proto__" || key === "constructor" || key === "prototype") throw new TypeError("Invalid form key");
                    if (!Object.prototype.hasOwnProperty.call(entry, "value")) throw new TypeError("Invalid form property");
                    // Builder methods are runtime behavior, not configuration.
                    if (typeof entry.value !== "function") result[key] = snapshot(entry.value, parents);
                }
            }
            // Runtime Date objects have no enumerable settings; retain the historical empty
            // data-object shape. User-entered date/range strings remain ordinary strings.
            return result;
        } finally {
            parents.delete(value);
        }
    }
    $.stringifyXX = function (formModel) {
        return JSON.stringify(snapshot(formModel, new Set()));
    };
})(typeof tzsemformjQuery === "undefined" ? jQuery : tzsemformjQuery);
