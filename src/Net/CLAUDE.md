# Net - multiplayer primitives

Purpose: host and client sessions over a transport; the host is the only one that simulates, partners send commands.
Classes: `HostSession`, `ClientSession`, `Transport`, `LoopbackTransport`, `SocketTransport`, `SteamTransport`, `StateChannel`, `Protocol`, `Reassembler`, `Player`, `NetEvent`
Entry: the game implements `StateChannel` (what its state is worth sending), picks a transport (`LoopbackTransport` for tests) and runs a `HostSession` / `ClientSession`. Commands: `Command\CommandBus`.
Tests: `SessionTest`, `SocketSessionTest`, `SocketTransportTest`, `ProtocolTest`, `SilenceTest`
Docs: "Multiplayer"
Before building anew: check this directory and the index in the root CLAUDE.md ("Index: what the engine already does").
