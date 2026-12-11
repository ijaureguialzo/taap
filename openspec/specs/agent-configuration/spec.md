# agent-configuration Specification

## Purpose

Lets users configure an agent in the web UI through a compact, always-visible panel in the agent detail page and a complete, dedicated advanced configuration page, so the most common changes stay one step away while the full configuration (including shared-filesystem folders and agent deletion) is fully available in a single screen.

## Requirements

### Requirement: Compact configuration panel
The system SHALL show, in the lateral column of the agent detail page, a compact configuration panel containing the model, the system prompt, the Internet toggle, and a read-only list of the permitted directories (shared-filesystem mounts) with their modes. The panel SHALL include a Save button and a link to the advanced configuration page.

#### Scenario: Save from the compact panel
- **WHEN** a user changes the model, the system prompt or the Internet toggle in the compact panel and saves
- **THEN** the changes are stored for the agent; changes to the model or system prompt reconfigure the agent as before, and changes to Internet reconfigure the egress proxy without recreating the container

#### Scenario: Read-only list of permitted directories
- **WHEN** a user opens the compact panel
- **THEN** the panel lists each permitted directory with its mode, read-only (no add/edit/remove controls)

### Requirement: Advanced configuration page
The system SHALL expose a dedicated advanced configuration page for each agent, reachable by a link from the compact panel, showing the full agent configuration: the model, the system prompt, the Internet toggle, the allowed-sites editor, the auto-restart toggle, a Save button, the shared-filesystem folders (list, picker, add, mode change, removal) and the agent deletion action.

#### Scenario: Save full configuration from the advanced page
- **WHEN** a user changes the model, the system prompt, the Internet toggle, the allowed sites or the auto-restart toggle in the advanced page and saves
- **THEN** the changes are stored with the same semantics as before: model/prompt/auto-restart changes apply the agent configuration as before, and Internet/sites changes reconfigure the egress proxy without recreating the container

#### Scenario: Delete agent from the advanced page
- **WHEN** a user confirms the deletion of an agent in the advanced configuration page
- **THEN** the agent is deleted as before (soft delete, container terminated) and the user is redirected to the agents list

### Requirement: Shared-filesystem editing in the advanced page
The system SHALL move the shared-filesystem folders editing (list with modes, picker, add, mode change, removal) from the compact panel to the advanced configuration page, applying changes immediately as before (restart without losing the agent's session).

#### Scenario: Owner adds a folder in the advanced page
- **WHEN** the owner of an agent adds a folder in the advanced page
- **THEN** the folder appears in the agent configuration and the container is recreated with the new mounts

#### Scenario: Owner changes a folder mode in the advanced page
- **WHEN** the owner changes a folder's mode in the advanced page and saves
- **THEN** the container is reprovisioned with the new mounts and the agent resumes its session
