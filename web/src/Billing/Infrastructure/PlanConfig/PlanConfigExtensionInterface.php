<?php

declare(strict_types=1);

namespace Billing\Infrastructure\PlanConfig;

/**
 * Interface for plugin-provided plan configuration extensions.
 * 
 * Plugins can implement this interface to add custom configuration fields
 * to subscription plans. The extension UI will be rendered in the admin
 * plan editor and plan snapshot viewer.
 * 
 * Registration example (in plugin's boot method):
 * ```php
 * $services->add(
 *     'my-plugin',
 *     MyPlanConfigExtension::class,
 *     PlanConfigExtensionInterface::class
 * );
 * ```
 * 
 * The extension key ('my-plugin') is used to namespace the config data
 * in the plan's config.extensions object, e.g.:
 * ```json
 * {
 *     "config": {
 *         "extensions": {
 *             "my-plugin": {
 *                 "is_enabled": true,
 *                 "limit": 10
 *             }
 *         }
 *     }
 * }
 * ```
 */
interface PlanConfigExtensionInterface
{
    /**
     * Return default values for this extension's config.
     * 
     * These defaults are used to initialize the Alpine.js model when
     * creating a new plan or when the extension config doesn't exist.
     * 
     * Example:
     * ```php
     * return [
     *     'is_enabled' => false,
     *     'limit' => null,
     * ];
     * ```
     * 
     * @return null|array<string, mixed> Default config values, or null if no defaults
     */
    public function getDefaults(): ?array;

    /**
     * Return the Twig template path for the plan editor UI.
     * 
     * The template receives these variables:
     * - `key`: The extension key used during registration
     * - `defaults`: The default values from getDefaults()
     * 
     * Template should use Alpine.js bindings like:
     * `x-model="model.config.extensions.{key}.field_name"`
     * 
     * Example: '@my-plugin/templates/admin/plan-config.twig'
     * 
     * @return string|null Template path, or null to skip rendering
     */
    public function getTemplatePath(): ?string;

    /**
     * Return the Twig template path for the plan snapshot viewer UI (readonly).
     * 
     * The template receives these variables:
     * - `key`: The extension key used during registration
     * - `defaults`: The default values from getDefaults()
     * 
     * Template should display values using Alpine.js bindings like:
     * `:checked="snapshot.config.extensions.{key}?.field_name ?? false"`
     * 
     * All inputs should be disabled since snapshots are immutable.
     * 
     * Example: '@my-plugin/templates/admin/plan-snapshot-config.twig'
     * 
     * @return string|null Template path, or null to skip rendering
     */
    public function getSnapshotTemplatePath(): ?string;
}
