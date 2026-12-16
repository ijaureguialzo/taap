# agent-graph Specification

## Purpose

Lets users see and edit the topology of their fleet of agents — agents, the
knowledge bases, MCP servers and shared-filesystem folders they are connected
to — in a single visual node-based canvas, so connections can be created and
removed without opening the settings pages.

## Requirements

### Requirement: Visual agent graph page
The system SHALL expose a «Grafo» tab in the web navigation bar that renders a
global, zoomable and pannable graph of every agent visible to the current user
(own agents for regular users, all agents for admins), with each agent node
carrying a badge showing its live status (offline, starting, idle, working,
waiting-approval, error, stopped).

#### Scenario: Global graph renders visible agents
- **WHEN** a user opens the «Grafo» tab
- **THEN** the graph shows every agent visible to that user (own for users,
  all for admins), each node showing its name and current status badge

#### Scenario: Live status badge updates
- **WHEN** an agent's status changes over reverb
- **THEN** its node badge on the canvas updates without a page reload

#### Scenario: Agent deleted
- **WHEN** an agent is deleted or the user is revoked
- **THEN** the agent and all its edges disappear from the graph

### Requirement: Typed edges per connection type
The system SHALL render one edge per connection type between the agent node
and the resource node: communication (agent↔agent, typed edge), knowledge
base (agent↔KB), MCP server (agent↔MCP) and shared-filesystem folder (agent↔FS).
The agent↔FS edge style SHALL reflect the mount mode (disabled/read_only/read_write).

#### Scenario: Agent connected to a KB
- **WHEN** an agent has a knowledge base connected
- **THEN** the agent and KB share a typed, draggable edge

#### Scenario: Agent connected to an MCP server
- **WHEN** an agent has an MCP server connected
- **THEN** the agent and server share a typed edge

#### Scenario: Agent has folder mounts
- **WHEN** an agent has a folder mount in read_only mode
- **THEN** the mount appears as an edge styled for read_only

#### Scenario: Mount disabled
- **WHEN** an agent has a folder mount in disabled mode
- **THEN** the mount edge appears dimmed and does not render as an active connection

### Requirement: Connection creation and removal from the graph
The system SHALL allow creating and removing any connection directly on the
canvas, applying identical rules and audit events as the advanced agent settings
page (KB/MCP connections restart the agent; FS mounts restart; comm edges are
persisted to the `agent_connections` table). The graph SHALL reflect changes made
in the settings page and vice versa (same source of truth).

#### Scenario: Create an agent↔agent connection
- **WHEN** a user draws a communication edge between two agents they own
- **THEN** a single symmetrical connection row is persisted and the edge appears on the canvas

#### Scenario: Remove a connection
- **WHEN** a user removes the edge between an agent and a knowledge base
- **THEN** the agent_knowledge_bases row is deleted and the edge disappears

#### Scenario: Sync between graph and settings page
- **WHEN** a user connects a KB in the graph and later opens the agent settings page
- **THEN** the same KB appears connected there (and vice versa)

### Requirement: Node position persistence
The system SHALL persist each user's node positions in a per-user layout (JSON
payload keyed by node id) and restore them on every visit to the graph page,
with a reset action that clears the persisted positions.

#### Scenario: Position restored on navigation
- **WHEN** a user drags an agent node and then navigates away and back
- **THEN** the node appears at the position it was left at

#### Scenario: Positions reset
- **WHEN** a user clicks the reset-layout control
- **THEN** persisted positions are cleared, nodes return to their computed layout and the reset persists too

### Requirement: Filter and search
The system SHALL provide a search text field and a filter control (agent, KB,
MCP server or FS folder) that hides nodes and edges that do not match, while
keeping them in the underlying store and in the persisted layout.

#### Scenario: Search narrows the canvas
- **WHEN** a user types «reportes» in the search field
- **THEN** only nodes and edges whose labels contain «reportes» remain visible

#### Scenario: Resource filter
- **WHEN** a user selects the «Bases de conocimiento» filter
- **THEN** only knowledge-base nodes and their edges are visible
