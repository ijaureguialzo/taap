import Foundation
import XCTest

@testable import Taap

/// Disponibilidad de runtimes en la creación de agentes (configure-agent-
/// runtime-availability, design D4/D5/D6): la lógica extraída de
/// `NewAgentSheet` (filtrado de plantillas, selección inicial, protección de
/// plantillas obsoletas) y la distinción entre lista vacía válida y error de
/// carga.
final class RuntimeAvailabilityTests: XCTestCase {
    private func runtime(_ id: String, _ label: String = "Runtime") -> RuntimeDTO {
        RuntimeDTO(id: id, label: label, formats: ["openai"])
    }

    private func template(_ id: Int, _ name: String, runtime: String) -> AgentTemplateDTO {
        AgentTemplateDTO(id: id, name: name, runtime: runtime, modelId: nil,
                         internet: false, cpu: nil, memory: nil)
    }

    // MARK: - Filtrado de plantillas por disponibilidad

    func test_visible_templates_keeps_only_those_with_enabled_runtimes() {
        let templates = [
            template(1, "Pi", runtime: "pi"),
            template(2, "Claude", runtime: "claude"),
            template(3, "Hermes", runtime: "hermes"),
        ]

        let visible = RuntimeAvailability.visibleTemplates(
            templates,
            enabledRuntimeIds: ["pi", "hermes"]
        )

        XCTAssertEqual(visible.map(\.id), [1, 3])
    }

    func test_visible_templates_with_no_enabled_runtimes_are_all_hidden() {
        let templates = [
            template(1, "Pi", runtime: "pi"),
            template(2, "Claude", runtime: "claude"),
        ]

        let visible = RuntimeAvailability.visibleTemplates(templates, enabledRuntimeIds: [])

        XCTAssertTrue(visible.isEmpty)
    }

    func test_visible_templates_keep_order_from_the_service() {
        let templates = [
            template(1, "Primero", runtime: "pi"),
            template(2, "Segundo", runtime: "hermes"),
            template(3, "Tercero", runtime: "codex"),
        ]

        let visible = RuntimeAvailability.visibleTemplates(
            templates,
            enabledRuntimeIds: ["codex", "pi", "hermes"]
        )

        XCTAssertEqual(visible.map(\.name), ["Primero", "Segundo", "Tercero"])
    }

    // MARK: - Selección inicial

    func test_initial_runtime_keeps_current_when_still_enabled() {
        let runtimes = [runtime("pi"), runtime("hermes"), runtime("claude")]

        XCTAssertEqual(
            RuntimeAvailability.initialRuntime(current: "hermes", enabledRuntimes: runtimes),
            "hermes"
        )
    }

    func test_initial_runtime_recalculates_when_current_is_disabled() {
        let runtimes = [runtime("pi"), runtime("hermes"), runtime("claude")]

        XCTAssertEqual(
            RuntimeAvailability.initialRuntime(current: "codex", enabledRuntimes: runtimes),
            "pi",
            "el runtime actual ya no está habilitado: se usa el primero habilitado"
        )
    }

    func test_initial_runtime_returns_nil_when_no_runtimes_enabled() {
        let current = RuntimeAvailability.initialRuntime(current: "pi", enabledRuntimes: [])

        XCTAssertNil(current, "sin habilitados la selección es nula (estado vacío)")
    }

    func test_initial_runtime_picks_first_enabled_on_fresh_mount() {
        let runtimes = [runtime("hermes"), runtime("codex")]

        XCTAssertEqual(
            RuntimeAvailability.initialRuntime(current: nil, enabledRuntimes: runtimes),
            "hermes"
        )
    }

    // MARK: - Protección de una plantilla obsoleta

    func test_template_is_applicable_when_runtime_is_enabled() {
        let t = template(1, "Revisor", runtime: "pi")

        XCTAssertTrue(
            RuntimeAvailability.isTemplateApplicable(t, enabledRuntimeIds: ["pi", "hermes"])
        )
    }

    func test_template_is_not_applicable_when_runtime_was_disabled() {
        let t = template(1, "Revisor", runtime: "pi")

        XCTAssertFalse(
            RuntimeAvailability.isTemplateApplicable(t, enabledRuntimeIds: ["hermes"]),
            "el runtime de la plantilla se deshabilitó antes de aplicarla"
        )
    }

    // MARK: - Estado de carga: lista vacía válida vs. error de carga (D6)

    func test_loaded_empty_list_is_the_empty_state_not_an_error() {
        let loaded: RuntimeAvailability.RuntimesLoadState = .loaded([])

        XCTAssertTrue(RuntimeAvailability.isEmptyState(loaded),
                      "lista vacía válida: todos deshabilitados")
    }

    func test_failed_load_is_not_the_empty_state() {
        let failed: RuntimeAvailability.RuntimesLoadState = .failed

        XCTAssertFalse(RuntimeAvailability.isEmptyState(failed),
                       "un fallo de carga se conserva como error, no como vacío")
    }

    func test_loading_is_not_the_empty_state() {
        let loading: RuntimeAvailability.RuntimesLoadState = .loading

        XCTAssertFalse(RuntimeAvailability.isEmptyState(loading))
    }

    func test_loaded_non_empty_list_is_not_the_empty_state() {
        let loaded: RuntimeAvailability.RuntimesLoadState = .loaded([runtime("pi")])

        XCTAssertFalse(RuntimeAvailability.isEmptyState(loaded))
    }

    // MARK: - enabledRuntimeIds

    func test_enabled_runtime_ids_maps_ids_in_service_order() {
        let runtimes = [runtime("pi"), runtime("claude"), runtime("opencode")]

        XCTAssertEqual(
            RuntimeAvailability.enabledRuntimeIds(runtimes),
            Set(["pi", "claude", "opencode"])
        )
    }
}
