import SwiftUI

struct AgentSettingsSheet: View {
    @EnvironmentObject var appState: AppState
    @Environment(\.dismiss) private var dismiss
    let agentId: Int
    var onSaved: (AgentDTO) -> Void

    @State private var agent: AgentDTO?
    @State private var models: [ModelDTO] = []
    @State private var selectedModel: Int?
    @State private var internet = false
    @State private var autoRestart = true
    @State private var systemPrompt = ""
    @State private var workingDir = ""
    @State private var allowedSitesText = ""
    @State private var cpuLimit = ""
    @State private var memoryLimit = ""
    @State private var mcpCatalog: [McpSummary] = []
    @State private var selectedMcp = Set<Int>()
    @State private var busy = false
    @State private var error: String?

    var body: some View {
        NavigationStack {
            Form {
                Section(appState.t("settings.model")) {
                    Picker("Modelo", selection: $selectedModel) {
                        Text("—").tag(nil as Int?)
                        ForEach(models) { model in
                            // Marca de salud (paridad web): proveedor con
                            // status "error" -> atenuado + etiqueta, sin
                            // bloquear la seleccion.
                            modelRow(model).tag(model.id)
                        }
                    }
                }

                Section {
                    Toggle(appState.t("settings.internet"), isOn: $internet)
                    Toggle(appState.t("settings.auto_restart"), isOn: $autoRestart)
                }

                Section(appState.t("settings.allowed_sites")) {
                    // Al volver de internet apagado la lista se ignora: la
                    // ocultamos pero la conservamos en memoria (la pagina web
                    // la conserva igualmente).
                    TextField("example.com", text: $allowedSitesText, axis: .vertical)
                        .lineLimit(3...8)
                        .textInputAutocapitalization(.never)
                        .autocorrectionDisabled()
                        .disabled(!internet)
                    Text(appState.t("settings.allowed_sites_hint"))
                        .font(.footnote)
                        .foregroundStyle(.secondary)
                    if !internet {
                        Text(appState.t("settings.allowed_sites_ignored"))
                            .font(.footnote)
                            .foregroundStyle(.secondary)
                    }
                }

                Section("MCP") {
                    if mcpCatalog.isEmpty {
                        Text("Sin servidores MCP disponibles")
                            .font(.footnote)
                            .foregroundStyle(.secondary)
                    }
                    ForEach(mcpCatalog) { server in
                        Toggle(isOn: bindingFor(server.id)) {
                            Label(server.name, systemImage: server.type == "http" ? "network" : "terminal")
                                .font(.body)
                        }
                    }
                }

                Section("Recursos") {
                    TextField("working_dir (opcional)", text: $workingDir)
                        .textInputAutocapitalization(.never)
                        .autocorrectionDisabled()
                    TextField(appState.t("settings.limits_cpu"), text: $cpuLimit)
                        .keyboardType(.decimalPad)
                        .textInputAutocapitalization(.never)
                        .autocorrectionDisabled()
                    TextField(appState.t("settings.limits_memory"), text: $memoryLimit)
                        .textInputAutocapitalization(.never)
                        .autocorrectionDisabled()
                }

                Section(appState.t("settings.system_prompt")) {
                    TextField("…", text: $systemPrompt, axis: .vertical)
                        .lineLimit(3...8)
                }

                if let error {
                    Section {
                        Text(error).font(.footnote).foregroundStyle(.red)
                    }
                }

                Section {
                    Button {
                        Task { await save() }
                    } label: {
                        if busy {
                            ProgressView().frame(maxWidth: .infinity)
                        } else {
                            Text(appState.t("settings.save")).frame(maxWidth: .infinity)
                        }
                    }
                    .disabled(busy)
                }
            }
            .navigationTitle(appState.t("settings.title"))
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                ToolbarItem(placement: .cancellationAction) {
                    Button("OK") { dismiss() }
                }
            }
            .task {
                do {
                    let a = try await appState.api.agent(id: agentId)
                    agent = a
                    internet = a.internetEnabled
                    autoRestart = a.autoRestart
                    systemPrompt = a.systemPrompt ?? ""
                    workingDir = a.workingDir ?? ""
                    allowedSitesText = a.allowedSites.joined(separator: "\n")
                    selectedModel = a.model?.id
                    selectedMcp = Set((a.mcpServers ?? []).map { $0.id })
                    if let cpu = a.cpu {
                        cpuLimit = cpu == cpu.rounded() ? "\(Int(cpu))" : "\(cpu)"
                    } else {
                        cpuLimit = ""
                    }
                    memoryLimit = a.memory ?? ""
                    // Solo los modelos compatibles con el runtime del agente
                    // (el runtime no es editable por la API; design D5: el
                    // cliente no decide, el servidor filtra). Un runtime que
                    // el orquestador no conoce → 422 en el filtro → caemos
                    // en la lista completa sin el filtro.
                    do {
                        models = try await appState.api.models(runtime: a.runtime)
                    } catch {
                        models = (try? await appState.api.models()) ?? []
                    }
                    mcpCatalog = (try? await appState.api.mcpServers()) ?? []
                } catch {
                    // el detalle sigue funcionando; solo no hay config
                }
            }
        }
    }

    private func bindingFor(_ id: Int) -> Binding<Bool> {
        Binding(
            get: { selectedMcp.contains(id) },
            set: { on in
                if on { selectedMcp.insert(id) } else { selectedMcp.remove(id) }
            }
        )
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

    /// Parsea y valida la lista de sitios permitidos (mismo criterio que
    /// el servidor: uno por línea, hostname válido, `*` solo como única
    /// entrada). Devuelve la lista normalizada (minúsculas, deduplicada) o
    /// nil con un error claro para el usuario.
    private func parseSites() -> [String]? {
        let entries = allowedSitesText
            .split(whereSeparator: { $0 == "\n" || $0 == "\r" })
            .map { $0.trimmingCharacters(in: .whitespaces).lowercased() }
            .filter { !$0.isEmpty }

        let wildcard = entries.contains("*")
        let other = entries.filter { $0 != "*" }

        if wildcard && !other.isEmpty {
            error = appState.t("settings.allowed_sites_invalid")
            return nil
        }

        let pattern = "^(?=.{1,253}$)[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$"
        guard let regex = try? NSRegularExpression(pattern: pattern, options: []) else {
            error = appState.t("settings.allowed_sites_invalid")
            return nil
        }

        for entry in other {
            // IPs y hosts internos no son sitios permitidos.
            if isIP(entry) || entry == "localhost" || entry.hasSuffix(".localhost")
                || entry == "host.docker.internal" || entry.hasPrefix("taap-") || entry.hasSuffix(".internal") {
                error = appState.t("settings.allowed_sites_invalid")
                return nil
            }
            let range = NSRange(entry.startIndex..<entry.endIndex, in: entry)
            if regex.firstMatch(in: entry, range: range) == nil {
                error = appState.t("settings.allowed_sites_invalid")
                return nil
            }
        }

        if wildcard {
            return ["*"]
        }

        return Array(Set(other)).sorted()
    }

    private func isIP(_ s: String) -> Bool {
        if s.contains(":") {
            return s.range(of: "^([0-9a-fA-F]{0,4}:)+[0-9a-fA-F]{0,4}$", options: .regularExpression) != nil
        }
        return s.range(of: "^\\d{1,3}(\\.\\d{1,3}){3}$", options: .regularExpression) != nil
    }

    /// Parsea el texto de CPU del formulario ("" → nil; decimal 0–32).
    /// Devuelve (valor, error de usuario).
    private func parseCpu() -> (value: Double?, error: String?) {
        let raw = cpuLimit.trimmingCharacters(in: .whitespaces)
        if raw.isEmpty { return (nil, nil) }
        let normalized = raw.replacingOccurrences(of: ",", with: ".")
        guard let value = Double(normalized), value >= 0, value <= 32 else {
            return (nil, appState.t("settings.invalid_limits_cpu"))
        }
        return (value, nil)
    }

    /// Parsea el texto de memoria ("" → nil; formato Docker: 512m, 1g, 1024k…).
    /// Devuelve (valor, error de usuario).
    private func parseMemory() -> (value: String?, error: String?) {
        let raw = memoryLimit.trimmingCharacters(in: .whitespaces)
        if raw.isEmpty { return (nil, nil) }
        let pattern = "^\\d+(\\.\\d+)?(b|k|kb|kib|m|mb|mib|g|gb|gib|t|tb)$"
        guard let regex = try? NSRegularExpression(pattern: pattern, options: [.caseInsensitive]) else {
            return (nil, appState.t("settings.invalid_limits_memory"))
        }
        let range = NSRange(raw.startIndex..<raw.endIndex, in: raw)
        guard regex.firstMatch(in: raw, range: range) != nil else {
            return (nil, appState.t("settings.invalid_limits_memory"))
        }
        return (raw, nil)
    }

    private func save() async {
        guard let agent else { return }
        busy = true
        error = nil
        guard let sites = parseSites() else { busy = false; return }
        let cpu: Double?
        let memory: String?
        let cpuParsed = parseCpu()
        if let message = cpuParsed.error {
            error = message; busy = false; return
        }
        cpu = cpuParsed.value
        let memoryParsed = parseMemory()
        if let message = memoryParsed.error {
            error = message; busy = false; return
        }
        memory = memoryParsed.value
        do {
            let updated = try await appState.api.updateAgent(id: agentId, AgentUpdate(
                name: agent.name, // la API lo exige (required); no se edita en v1
                description: agent.description,
                model_id: selectedModel,
                system_prompt: systemPrompt.isEmpty ? nil : systemPrompt,
                internet_enabled: internet,
                auto_restart: autoRestart,
                working_dir: workingDir.isEmpty ? nil : workingDir,
                mcp_server_ids: Array(selectedMcp).sorted(),
                allowed_sites: sites,
                cpu: cpu,
                memory: memory
            ))
            onSaved(updated)
            dismiss()
        } catch let error as ApiClient.ApiError {
            // El 422 de formato (el servidor lo aplica en todo caso) se
            // muestra con la cadena localizada, no el crudo de Laravel.
            self.error = error == .incompatibleModel
                ? appState.t("agents.model_incompatible")
                : error.localizedDescription
        } catch {
            self.error = error.localizedDescription
        }
        busy = false
    }
}
