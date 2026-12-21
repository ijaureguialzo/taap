import SwiftUI

struct NewAgentSheet: View {
    @EnvironmentObject var appState: AppState
    @Environment(\.dismiss) private var dismiss

    var onCreated: (Int) -> Void

    @State private var name = ""
    /// Runtimes HABILITADOS recibidos del servicio (GET /v1/runtimes ya
    /// vienen filtrados por disponibilidad; spec agent-runtimes / ios-client
    /// "Runtimes desde el servicio"). Nunca hardcodeados.
    @State private var runtimes: [RuntimeDTO] = []
    /// Estado de la carga de runtimes (D6): una lista vacía VÁLIDA
    /// (todos deshabilitados) se distingue de un fallo de carga.
    @State private var loadState: RuntimeAvailability.RuntimesLoadState = .loading
    @State private var runtime: String?
    @State private var models: [ModelDTO] = []
    @State private var modelId: Int?
    /// Modelo descartado al cambiar de runtime (aviso visible +
    /// re-restauracion, misma semantica que la web sobre ids de modelo).
    @State private var discardedModel: ModelDTO?
    @State private var internet = false
    /// Límites de recursos de la plantilla aplicada (modificables antes de crear).
    @State private var cpuLimit = ""
    @State private var memoryLimit = ""
    @State private var templates: [AgentTemplateDTO] = []
    @State private var selectedTemplateId: Int? = nil
    @State private var applyingTemplate = false
    @State private var busy = false
    @State private var error: String?

    private var selectedTemplate: AgentTemplateDTO? {
        templates.first(where: { $0.id == selectedTemplateId })
    }

    /// Estado vacío (todos deshabilitados): lista vacía válida, no un
    /// error de carga (D6).
    private var showNoRuntimesState: Bool {
        RuntimeAvailability.isEmptyState(loadState)
    }

    var body: some View {
        NavigationStack {
            Form {
                Section {
                    TextField("mi-agente", text: $name)
                        .textInputAutocapitalization(.never)
                        .autocorrectionDisabled()
                    // Picker construido desde la API: los runtimes HABILITADOS
                    // (ya filtrados por el servicio), con las etiquetas de registro.
                    if !runtimes.isEmpty {
                        Picker("Runtime", selection: $runtime) {
                            ForEach(runtimes) { rt in
                                Text(rt.label).tag(Optional(rt.id))
                            }
                        }
                    }

                    // Estado vacío (todos deshabilitados): explicación y
                    // creación deshabilitada (D6). Distinto de un error de
                    // carga, que conserva su mensaje actual.
                    if showNoRuntimesState {
                        Text(appState.t("agents.no_runtimes"))
                            .font(.footnote)
                            .foregroundStyle(.secondary)
                    }
                    if !templates.isEmpty {
                        Picker(appState.t("agents.template"), selection: $selectedTemplateId) {
                            Text(appState.t("agents.template_none")).tag(nil as Int?)
                            ForEach(templates) { template in
                                Text(template.name).tag(template.id)
                            }
                        }
                        Button {
                            Task { await applyTemplate() }
                        } label: {
                            Text(appState.t("agents.template_apply"))
                        }
                        .disabled(selectedTemplate == nil)
                        .font(.caption)
                    }

                    Picker(appState.t("agents.model"), selection: $modelId) {
                        Text("—").tag(nil as Int?)
                        ForEach(models) { model in
                            modelRow(model).tag(model.id)
                        }
                    }
                    // Marca de salud (paridad web): proveedor con status
                    // "error" -> atenuado + etiqueta, sin bloquear.
                    if let discarded = discardedModel {
                        Text(appState.t("agents.model_discarded", vars: [
                            "model": discarded.displayName,
                            "provider": discarded.provider ?? "?",
                            "runtime": runtimeLabel,
                        ]))
                        .font(.footnote)
                        .foregroundStyle(TaapColor.warning)
                    }
                }

                Section {
                    Toggle(appState.t("agents.internet"), isOn: $internet)
                }

                Section {
                    TextField(appState.t("settings.limits_cpu"), text: $cpuLimit)
                        .keyboardType(.decimalPad)
                        .textInputAutocapitalization(.never)
                        .autocorrectionDisabled()
                    TextField(appState.t("settings.limits_memory"), text: $memoryLimit)
                        .textInputAutocapitalization(.never)
                        .autocorrectionDisabled()
                } header: {
                    Text(appState.t("settings.limits_row_title"))
                }

                if let error {
                    Section {
                        Text(error).foregroundStyle(.red).font(.footnote)
                    }
                }

                Section {
                    Button {
                        Task { await create() }
                    } label: {
                        if busy {
                            ProgressView().frame(maxWidth: .infinity)
                        } else {
                            Text(appState.t("agents.start"))
                                .frame(maxWidth: .infinity)
                        }
                    }
                    // Sin runtimes cargados (orquestador viejo: 404) o sin
                    // modelo elegido, la creacion queda deshabilitada.
                    .buttonStyle(.glassProminent)
                    .disabled(busy || name.isEmpty || modelId == nil || runtimes.isEmpty)
                }
            }
            .navigationTitle(appState.t("agents.new"))
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                ToolbarItem(placement: .cancellationAction) {
                    Button("OK") { dismiss() }
                }
            }
            .task {
                await loadRuntimesAndModels()
            }
            .onChange(of: runtime) { _, newRuntime in
                guard !applyingTemplate else { return }
                handleRuntimeChange(newRuntime)
            }
            .onChange(of: modelId) { _, newModelId in
                // Al elegir (de nuevo) un modelo, el aviso de descarte deja
                // de aplicar (igual que la web).
                if newModelId != nil { discardedModel = nil }
            }
        }
    }

    // MARK: - Carga

    /// Carga inicial (D4/D6): runtimes habilitados del servicio, plantillas
    /// filtradas por ellos y selección inicial sobre lo habilitado. Se
    /// distingue lista vacía válida (todos deshabilitados) de fallo de carga
    /// (que conserva su mensaje de error actual, sin fallback hardcodeado).
    private func loadRuntimesAndModels() async {
        loadState = .loading
        do {
            let list = try await appState.api.runtimes()
            loadState = .loaded(list)
            runtimes = list
            error = nil
            // Plantillas: best-effort, filtradas por los runtimes habilitados
            // recibidos (D5). Toda plantilla se conserva en el servicio; solo
            // se oculta del selector.
            let allTemplates = (try? await appState.api.templates()) ?? []
            templates = RuntimeAvailability.visibleTemplates(
                allTemplates,
                enabledRuntimeIds: RuntimeAvailability.enabledRuntimeIds(list)
            )
            // Selección inicial recalculada si el runtime actual ya no es
            // habilitado (D4); sin habilitados, la selección queda nula.
            let current = runtime
            let next = RuntimeAvailability.initialRuntime(current: current, enabledRuntimes: list)
            if next != current {
                // Fijar el runtime dispara .onChange -> carga los modelos.
                runtime = next
            } else {
                // Runtime ya fijado (path defensivo; p. ej. vista re-montada
                // con estado previo): la carga no depende de onChange.
                await refreshForRuntime(runtime ?? "")
            }
        } catch {
            loadState = .failed
            runtimes = []
            models = []
            runtime = nil
            self.error = appState.t("agents.runtimes_load_error")
        }
    }

    /// Aplica una plantilla: runtime, modelo e Internet. El modelo solo se
    /// aplica si sigue siendo compatible con su runtime. Antes de aplicar,
    /// se re-valida su runtime contra la disponibilidad AHORA (D5): el
    /// formulario pudo abrirse con el runtime habilitado y el admin lo
    /// deshabilitara despues; en ese caso la plantilla no se aplica ni se
    /// borra y se muestra un error claro.
    private func applyTemplate() async {
        guard let template = selectedTemplate else { return }

        // Re-fetch best-effort (fallback: la lista ya recibida); el servidor
        // sigue siendo la autoridad al crear.
        let freshEnabled: Set<String>
        do {
            freshEnabled = RuntimeAvailability.enabledRuntimeIds(try await appState.api.runtimes())
        } catch {
            freshEnabled = RuntimeAvailability.enabledRuntimeIds(runtimes)
        }

        guard RuntimeAvailability.isTemplateApplicable(template, enabledRuntimeIds: freshEnabled) else {
            error = appState.t("agents.template_runtime_disabled", vars: ["name": template.name])
            return
        }

        applyingTemplate = true

        runtime = template.runtime
        internet = template.internet
        // Límites de la plantilla pre-rellenados (modificables por el usuario).
        cpuLimit = template.cpu.map { $0 == $0.rounded() ? "\(Int($0))" : "\($0)" } ?? ""
        memoryLimit = template.memory ?? ""

        await refreshForRuntime(template.runtime)

        if let id = template.modelId, models.contains(where: { $0.id == id }) {
            modelId = id
            discardedModel = nil
        } else {
            modelId = nil
        }

        applyingTemplate = false
    }

    /// Al cambiar de runtime (design D5): re-fetch de `models(runtime:)` y
    /// descarte/re-restauracion replicando la logica de la web (que opera
    /// sobre ids de modelo, no sobre formato: el cliente NUNCA decide la
    /// compatibilidad, la lista filtrada por el servidor es la respuesta).
    private func refreshForRuntime(_ newRuntime: String) async {
        guard !newRuntime.isEmpty else { return }
        let previousSelection = modelId.flatMap { id in models.first(where: { $0.id == id }) }
        let previousDiscard = discardedModel

        guard let list = try? await appState.api.models(runtime: newRuntime) else {
            // Fallo de red / orquestador viejo: se conserva la lista previa;
            // la creacion sigue gobernada por el estado de runtimes.
            return
        }
        models = list

        if let previousSelection {
            if list.contains(where: { $0.id == previousSelection.id }) {
                // Sigue compatible: un descarte previo queda resuelto.
                if discardedModel?.id == previousSelection.id {
                    modelId = previousSelection.id
                    discardedModel = nil
                }
            } else if modelId == previousSelection.id {
                // Incompatible con el nuevo runtime: descarte + aviso.
                discardedModel = previousSelection
                modelId = nil
            }
        }

        if let previousDiscard, modelId == nil,
           list.contains(where: { $0.id == previousDiscard.id }) {
            // Volver a un runtime compatible: se re-restaura sin obligar a
            // re-seleccionar.
            modelId = previousDiscard.id
            discardedModel = nil
        }
    }

    private func handleRuntimeChange(_ newRuntime: String?) {
        guard let newRuntime else { return }
        Task { await refreshForRuntime(newRuntime) }
    }

    // MARK: - Filas del picker

    private var runtimeLabel: String {
        runtimes.first(where: { $0.id == runtime })?.label ?? runtime ?? "?"
    }

    private func modelRow(_ model: ModelDTO) -> some View {
        Group {
            if model.isUnhealthy {
                Text("\(model.displayName) (\(model.provider ?? "?")) · \(appState.t("agents.unhealthy"))")
            } else {
                Text("\(model.displayName) (\(model.provider ?? "?"))")
            }
        }
        .foregroundStyle(model.isUnhealthy ? AnyShapeStyle(.secondary) : AnyShapeStyle(.primary))
    }

    // MARK: - Creacion

    private func parseLimits() -> (cpu: Double?, memory: String?, error: String?) {
        let rawCpu = cpuLimit.trimmingCharacters(in: .whitespaces)
        var cpu: Double? = nil
        if !rawCpu.isEmpty {
            let normalized = rawCpu.replacingOccurrences(of: ",", with: ".")
            guard let value = Double(normalized), value >= 0, value <= 32 else {
                return (nil, nil, appState.t("settings.invalid_limits_cpu"))
            }
            cpu = value
        }
        let rawMemory = memoryLimit.trimmingCharacters(in: .whitespaces)
        if !rawMemory.isEmpty {
            let pattern = "^\\d+(\\.\\d+)?(b|k|kb|kib|m|mb|mib|g|gb|gib|t|tb)$"
            guard let regex = try? NSRegularExpression(pattern: pattern, options: [.caseInsensitive]) else {
                return (nil, nil, appState.t("settings.invalid_limits_memory"))
            }
            let range = NSRange(rawMemory.startIndex..<rawMemory.endIndex, in: rawMemory)
            guard regex.firstMatch(in: rawMemory, range: range) != nil else {
                return (nil, nil, appState.t("settings.invalid_limits_memory"))
            }
        }
        return (cpu, rawMemory.isEmpty ? nil : rawMemory, nil)
    }

    private func create() async {
        guard let modelId, let runtime else { return }
        // Sin runtimes seleccionables (todos deshabilitados) la creación no
        // ocurre; el estado vacío ya lo indica en la UI.
        busy = true
        error = nil
        let (cpu, memory, limitsError) = parseLimits()
        if let limitsError {
            self.error = limitsError
            busy = false
            return
        }
        do {
            let agent = try await appState.api.createAgent(
                name: name,
                runtime: runtime,
                modelId: modelId,
                internet: internet,
                cpu: cpu,
                memory: memory
            )
            await appState.refreshAgents()
            onCreated(agent.id)
        } catch let error as ApiClient.ApiError {
            // El 422 de formato / runtime (el servidor lo aplica en todo
            // caso) se muestra con la cadena localizada, no el crudo de Laravel.
            self.error = error == .incompatibleModel
                ? appState.t("agents.model_incompatible")
                : error == .runtimeDisabled
                    ? appState.t("agents.runtime_disabled")
                    : error.localizedDescription
        } catch {
            self.error = error.localizedDescription
        }
        busy = false
    }
}
