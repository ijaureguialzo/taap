import Foundation

/// Lógica de disponibilidad de runtimes para la creación de agentes
/// (configure-agent-runtime-availability, design D4/D5/D6): separada de
/// `NewAgentSheet` para poder testearla directamente.
///
/// La disponibilidad la decide el servicio: aquí solo se REFIERE la lista
/// de runtimes habilitados (`GET /v1/runtimes`, ya filtrada) y se aplica a
/// la selección inicial, las plantillas y la reasignación de la
/// plantilla antes de aplicarla.
enum RuntimeAvailability {
    /// Ids de los runtimes habilitados, en el orden del servicio.
    static func enabledRuntimeIds(_ runtimes: [RuntimeDTO]) -> Set<String> {
        Set(runtimes.map(\.id))
    }

    /// Plantillas visibles en el selector: solo las cuyo runtime está
    /// entre los habilitados recibidos (D5). Las demás se conservan en el
    /// servicio pero no aparecen.
    static func visibleTemplates(
        _ templates: [AgentTemplateDTO],
        enabledRuntimeIds: Set<String>
    ) -> [AgentTemplateDTO] {
        templates.filter { enabledRuntimeIds.contains($0.runtime) }
    }

    /// Selección inicial de runtime: si el actual sigue habilitado, se
    /// conserva; en caso contrario se recalcula como el primero de la lista
    /// habilitada; sin habilitados, la selección es nula (estado vacío).
    static func initialRuntime(
        current: String?,
        enabledRuntimes: [RuntimeDTO]
    ) -> String? {
        if let current, enabledRuntimes.contains(where: { $0.id == current }) {
            return current
        }
        return enabledRuntimes.first?.id
    }

    /// ¿La plantilla se puede aplicar con los runtimes habilitados
    /// recibidos? (D5: comprobar de nuevo antes de aplicar una selección
    /// previa, no solo al cargar el formulario.)
    static func isTemplateApplicable(
        _ template: AgentTemplateDTO,
        enabledRuntimeIds: Set<String>
    ) -> Bool {
        enabledRuntimeIds.contains(template.runtime)
    }

    /// Estado de la carga de la lista de runtimes (D6): una lista vacía
    /// VÁLIDA (todos deshabilitados) se distingue de un fallo de carga, que
    /// conserva su mensaje de error actual.
    enum RuntimesLoadState: Equatable {
        case loading
        case failed
        case loaded([RuntimeDTO])
    }

    /// Verdadero si la carga terminó y la lista está vacía: el estado sin
    /// runtimes (todos deshabilitados), no un error de carga.
    static func isEmptyState(_ state: RuntimesLoadState) -> Bool {
        if case .loaded(let list) = state {
            return list.isEmpty
        }
        return false
    }
}
