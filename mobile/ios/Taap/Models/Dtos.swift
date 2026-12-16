import Foundation

// MARK: - Auth

struct LoginRequest: Encodable {
    let email: String
    let password: String
}

/// Respuesta de login: cuando el usuario tiene 2FA habilitado, solo lleva
/// `requiresTwoFactor` + `challenge` (un token HMAC de corta vida) — sin
/// token ni usuario. Al completar el reto, `twoFactorChallenge` responde
/// como un login normal (token + user).
struct LoginResponse: Decodable {
    let requiresTwoFactor: Bool
    let challenge: String?
    let token: String?
    let user: UserDTO?

    enum CodingKeys: String, CodingKey {
        case requiresTwoFactor = "requires_two_factor"
        case challenge, token, user
    }
}

struct TwoFactorChallengeRequest: Encodable {
    let challenge: String
    let code: String?
    let recoveryCode: String?

    enum CodingKeys: String, CodingKey {
        case challenge, code
        case recoveryCode = "recovery_code"
    }
}

// MARK: - Usuarios

struct UserDTO: Decodable, Identifiable, Hashable {
    let id: Int
    let name: String
    let email: String
    let role: String?
    let active: Bool?
    let agentQuota: Int?
    let runningAgents: Int?

    var isAdmin: Bool { role == "admin" }

    enum CodingKeys: String, CodingKey {
        case id, name, email, role, active
        case agentQuota = "agent_quota"
        case runningAgents = "running_agents"
    }
}

// MARK: - Agentes

struct AgentDTO: Decodable, Identifiable, Hashable {
    let id: Int
    let name: String
    let description: String?
    let runtime: String
    var status: String
    let model: ModelSummary?
    let internetEnabled: Bool
    let autoRestart: Bool
    let systemPrompt: String?
    let workingDir: String?
    let owner: OwnerDTO?
    let lastActiveAt: String?
    let mcpServers: [McpSummary]?
    /// Lista de sitios permitidos (hostless permitidos por agente,
    /// per-agent-egress-allowlist). Ausente en un orquestador viejo -> [].
    let allowedSites: [String]
    /// Límite de CPU (decimal, p. ej. 2.5). Ausente en un orquestador viejo
    /// -> nil (sin límite, spec agent-resource-limits).
    let cpu: Double?
    /// Límite de memoria en formato Docker (p. ej. "512m", "1g").
    let memory: String?

    enum CodingKeys: String, CodingKey {
        case id, name, description, runtime, status, model, owner
        case internetEnabled = "internet_enabled"
        case autoRestart = "auto_restart"
        case systemPrompt = "system_prompt"
        case workingDir = "working_dir"
        case lastActiveAt = "last_active_at"
        case mcpServers = "mcp_servers"
        case allowedSites = "allowed_sites"
        case cpu, memory
    }

    init(from decoder: Decoder) throws {
        let c = try decoder.container(keyedBy: CodingKeys.self)
        id = try c.decode(Int.self, forKey: .id)
        name = try c.decode(String.self, forKey: .name)
        description = try c.decodeIfPresent(String.self, forKey: .description)
        runtime = try c.decode(String.self, forKey: .runtime)
        status = try c.decode(String.self, forKey: .status)
        model = try c.decodeIfPresent(ModelSummary.self, forKey: .model)
        internetEnabled = try c.decode(Bool.self, forKey: .internetEnabled)
        autoRestart = try c.decode(Bool.self, forKey: .autoRestart)
        systemPrompt = try c.decodeIfPresent(String.self, forKey: .systemPrompt)
        workingDir = try c.decodeIfPresent(String.self, forKey: .workingDir)
        owner = try c.decodeIfPresent(OwnerDTO.self, forKey: .owner)
        lastActiveAt = try c.decodeIfPresent(String.self, forKey: .lastActiveAt)
        mcpServers = try c.decodeIfPresent([McpSummary].self, forKey: .mcpServers)
        // Tolerante a orquestadores viejos (campo ausente -> lista vacia).
        allowedSites = try c.decodeIfPresent([String].self, forKey: .allowedSites) ?? []
        // Tolerante a orquestadores viejos: ausente -> nil (sin límite).
        cpu = try c.decodeIfPresent(Double.self, forKey: .cpu)
        memory = try c.decodeIfPresent(String.self, forKey: .memory)
    }

    var statusColorName: String {
        switch status {
        case "idle": return "green"
        case "working": return "blue"
        case "waiting-approval": return "orange"
        case "error": return "red"
        case "starting": return "yellow"
        default: return "gray"
        }
    }
}

struct OwnerDTO: Decodable, Hashable {
    let id: Int
    let name: String
}

struct ModelSummary: Decodable, Hashable {
    let id: Int
    let name: String?
    let provider: String?

    var displayName: String { name ?? provider ?? "modelo \(id)" }
}

struct McpSummary: Decodable, Identifiable, Hashable {
    let id: Int
    let name: String
    let type: String?
}

/// Cambios de config de agente. La API (`PUT /agents/{id}`) exige `name`
/// (required); los opcionales se codifican solo si hay valor, para que un
/// cambio parcial no pise el resto.
struct AgentUpdate: Encodable {
    let name: String?
    let description: String?
    let model_id: Int?
    let system_prompt: String?
    let internet_enabled: Bool?
    let auto_restart: Bool?
    let working_dir: String?
    let mcp_server_ids: [Int]?
    /// Lista de sitios permitidos (hostnames); solo se codifica si viene.
    let allowed_sites: [String]?
    /// Límite de CPU (decimal); solo se codifica si viene. nil = sin límite.
    let cpu: Double?
    /// Límite de memoria en formato Docker; solo se codifica si viene.
    let memory: String?

    init(name: String? = nil, description: String? = nil, model_id: Int? = nil,
         system_prompt: String? = nil, internet_enabled: Bool? = nil,
         auto_restart: Bool? = nil, working_dir: String? = nil,
         mcp_server_ids: [Int]? = nil, allowed_sites: [String]? = nil,
         cpu: Double? = nil, memory: String? = nil) {
        self.name = name
        self.description = description
        self.model_id = model_id
        self.system_prompt = system_prompt
        self.internet_enabled = internet_enabled
        self.auto_restart = auto_restart
        self.working_dir = working_dir
        self.mcp_server_ids = mcp_server_ids
        self.allowed_sites = allowed_sites
        self.cpu = cpu
        self.memory = memory
    }

    enum CodingKeys: String, CodingKey {
        case name, description, system_prompt
        case model_id = "model_id"
        case internet_enabled = "internet_enabled"
        case auto_restart = "auto_restart"
        case working_dir = "working_dir"
        case mcp_server_ids = "mcp_server_ids"
        case allowed_sites = "allowed_sites"
        case cpu, memory
    }

    func encode(to encoder: Encoder) throws {
        var c = encoder.container(keyedBy: CodingKeys.self)
        if let name { try c.encode(name, forKey: .name) }
        if let description { try c.encode(description, forKey: .description) }
        if let model_id { try c.encode(model_id, forKey: .model_id) }
        if let system_prompt { try c.encode(system_prompt, forKey: .system_prompt) }
        if let internet_enabled { try c.encode(internet_enabled, forKey: .internet_enabled) }
        if let auto_restart { try c.encode(auto_restart, forKey: .auto_restart) }
        if let working_dir { try c.encode(working_dir, forKey: .working_dir) }
        if let mcp_server_ids { try c.encode(mcp_server_ids, forKey: .mcp_server_ids) }
        if let allowed_sites { try c.encode(allowed_sites, forKey: .allowed_sites) }
        // null explícito: permite LIMPIAR el límite (el servidor lo lee como
        // null → sin límite). Los demás campos opcionales siguen ausentes.
        if let cpu { try c.encode(cpu, forKey: .cpu) } else { try c.encodeNil(forKey: .cpu) }
        if let memory { try c.encode(memory, forKey: .memory) } else { try c.encodeNil(forKey: .memory) }
    }
}

// MARK: - Modelos y proveedores

struct ModelDTO: Decodable, Identifiable, Hashable {
    let id: Int
    let modelId: String
    let name: String?
    /// `GET /models` devuelve el NOMBRE del proveedor (string), no un
    /// objeto: decodificarlo como ProviderSummary hundia la lista entera.
    let provider: String?
    /// Formato de alambre del proveedor (openai/anthropic/other). Campo
    /// aditivo del orquestador (ios-model-runtime-compatibility):
    /// `decodeIfPresent` para que un orquestador viejo sin el campo no
    /// rompa la decodificacion (design D5/D6).
    let providerType: String?
    /// Salud del proveedor (ok/error) o null si no ha sido comprobado.
    /// `"error"` -> la UI lo marca atenuado + «no sano» (paridad web).
    let providerStatus: String?

    var displayName: String { name ?? modelId }

    /// Proveedor marcado como no sano: la UI lo atenúa y etiqueta, sin
    /// bloquear la seleccion (spec ios-client "Marca de proveedor no sano").
    var isUnhealthy: Bool { providerStatus == "error" }

    enum CodingKeys: String, CodingKey {
        case id, name, provider
        case modelId = "model_id"
        case providerType = "provider_type"
        case providerStatus = "provider_status"
    }

    init(from decoder: Decoder) throws {
        let c = try decoder.container(keyedBy: CodingKeys.self)
        id = try c.decode(Int.self, forKey: .id)
        modelId = try c.decode(String.self, forKey: .modelId)
        name = try c.decodeIfPresent(String.self, forKey: .name)
        provider = try c.decodeIfPresent(String.self, forKey: .provider)
        providerType = try c.decodeIfPresent(String.self, forKey: .providerType)
        providerStatus = try c.decodeIfPresent(String.self, forKey: .providerStatus)
    }
}

struct ProviderSummary: Decodable, Hashable {
    let id: Int
    let name: String?
    let type: String?
}

struct ProviderDTO: Decodable, Identifiable, Hashable {
    let id: Int
    let name: String
    let type: String?
    let baseUrl: String
    let models: [ModelDTO]?

    enum CodingKeys: String, CodingKey {
        case id, name, type, models
        case baseUrl = "base_url"
    }
}

// MARK: - Runtimes del registro

/// Un runtime soportado por el servicio, tal y como lo expone
/// `GET /v1/runtimes` (ios-model-runtime-compatibility, design D2):
/// identificador, etiqueta de registro y formatos de alambre que consume.
struct RuntimeDTO: Decodable, Identifiable, Hashable {
    let id: String
    let label: String
    /// Formatos de alambre que consume (openai/anthropic). Informativo:
    /// el cliente NUNCA decide la compatibilidad localmente (design D5);
    /// la lista de modelos filtrada por el servidor es la fuente de verdad.
    let formats: [String]?
}

struct RuntimesEnvelope: Decodable { let runtimes: [RuntimeDTO] }

// MARK: - Chat

struct ChatMessageDTO: Decodable, Identifiable, Hashable {
    let id: Int
    let agentId: Int
    let author: String
    let content: String
    let meta: [String: String]?
    let createdAt: String?

    enum CodingKeys: String, CodingKey {
        case id, author, content, meta
        case agentId = "agent_id"
        case createdAt = "created_at"
    }

    var isUser: Bool { author == "user" }
    var isAgent: Bool { author == "agent" }
}

struct MessageRequest: Encodable {
    let content: String
}

// MARK: - Reverb

struct AgentEventPayload: Decodable {
    let agentId: Int?
    let type: String
    let payload: [String: JSONValue]?
    let at: String?

    enum CodingKeys: String, CodingKey {
        case type, payload, at
        case agentId = "agent_id"
    }
}

// MARK: - Linea de tiempo (7.2 / spec ios-client: chat parity)

struct TimelineWindowDTO: Decodable, Identifiable, Hashable {
    var id: String { "\(start)-\(toolCalls)-\(open)" }
    let start: String
    let end: String?
    let open: Bool
    let duration: String
    let toolCalls: Int
    let tools: [String]
    let approvals: Int
    let errors: Int
    let messages: Int
    let note: String?

    enum CodingKeys: String, CodingKey {
        case start, end, open, duration, tools, approvals, errors, messages, note
        case toolCalls = "tool_calls"
    }
}

struct TimelineResponse: Decodable {
    let agentStatus: String
    let windows: [TimelineWindowDTO]

    enum CodingKeys: String, CodingKey {
        case windows
        case agentStatus = "agent_status"
    }
}

enum JSONValue: Decodable, Encodable, Hashable {
    case string(String)
    case number(Double)
    case bool(Bool)
    case null
    case object([String: JSONValue])
    case array([JSONValue])

    init(from decoder: Decoder) throws {
        let c = try decoder.singleValueContainer()
        if c.decodeNil() { self = .null }
        else if let b = try? c.decode(Bool.self) { self = .bool(b) }
        else if let n = try? c.decode(Double.self) { self = .number(n) }
        else if let s = try? c.decode(String.self) { self = .string(s) }
        else if let o = try? c.decode([String: JSONValue].self) { self = .object(o) }
        else if let a = try? c.decode([JSONValue].self) { self = .array(a) }
        else { self = .null }
    }

    var stringValue: String? {
        if case .string(let s) = self { return s }
        return nil
    }

    func encode(to encoder: Encoder) throws {
        var c = encoder.singleValueContainer()
        switch self {
        case .string(let s): try c.encode(s)
        case .number(let n): try c.encode(n)
        case .bool(let b): try c.encode(b)
        case .null: try c.encodeNil()
        case .object(let o): try c.encode(o)
        case .array(let a): try c.encode(a)
        }
    }
}

// MARK: - Archivos (explorador de FS compartido)

struct FileEntryDTO: Decodable, Identifiable, Hashable {
    let name: String
    let type: String
    let size: Int
    let mtime: String
    let owner: String?

    var id: String { name }
    var isDir: Bool { type == "dir" }
    /// Cuota de tamaño legible (0 B si es directorio).
    var sizeDisplay: String {
        isDir ? "—" : ByteCountFormatter.string(fromByteCount: Int64(size), countStyle: .file)
    }

    enum CodingKeys: String, CodingKey {
        case name, type, size, mtime, owner
    }
}

struct FilesEnvelope: Decodable {
    let path: String
    let entries: [FileEntryDTO]
}

struct CreateFolderResponse: Decodable {
    let path: String
}

struct RenameResponse: Decodable {
    let path: String
}

struct DeletedResponse: Decodable {
    let deleted: String?
}

// MARK: - Plantillas de agente

struct AgentTemplateDTO: Decodable, Identifiable, Hashable {
    let id: Int
    let name: String
    let runtime: String
    let modelId: Int?
    let internet: Bool
    let cpu: Double?
    let memory: String?

    enum CodingKeys: String, CodingKey {
        case id, name, runtime, internet, cpu, memory
        case modelId = "model_id"
    }
}

struct TemplatesEnvelope: Decodable { let templates: [AgentTemplateDTO] }
