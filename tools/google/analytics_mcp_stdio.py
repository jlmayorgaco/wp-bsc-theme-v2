"""Google's analytics-mcp over local stdio, with BSC's read-only Windows credential."""
import asyncio
import json
from pathlib import Path
import subprocess
import sys
from time import monotonic
from types import SimpleNamespace

import anyio
from analytics_mcp import coordinator
from mcp.server.stdio import stdio_server
from mcp.shared.message import ServerMessageMetadata, SessionMessage

PROPERTY = "558061553"
TOOLS = {"run_report", "run_funnel_report", "run_realtime_report"}
NODE = Path(sys.argv[1]).resolve(strict=True)
CONNECT = Path(__file__).resolve().parents[1] / "bsc-ga4-connect.cjs"


def read_session():
    # Reuse the same protected grant as the daily close. No credentials in CLI,
    # files, environment, MCP responses or logs. Never fall back to another ADC.
    result = subprocess.run(
        [str(NODE), "-e",
         "require(process.argv[1]).session().then(s=>process.stdout.write(JSON.stringify(s))).catch(()=>process.exit(1))",
         str(CONNECT)],
        timeout=45, check=True, capture_output=True, creationflags=subprocess.CREATE_NO_WINDOW,
    )
    auth = json.loads(result.stdout)
    if str(auth["property"]) != PROPERTY or not auth["token"]:
        raise ValueError("Unexpected property")
    return auth["token"]


async def authorize(source, sink):
    token, expires = None, 0
    async with sink:
        async for message in source:
            if isinstance(message, SessionMessage):
                body = message.message.model_dump(by_alias=True, exclude_none=True)
                params = body.get("params", {})
                if (body.get("method") == "tools/call" and params.get("name") in TOOLS
                        and str(params.get("arguments", {}).get("property_id")) in
                        (PROPERTY, "properties/" + PROPERTY)):
                    if monotonic() >= expires:
                        try:
                            token = await asyncio.to_thread(read_session)
                            expires = monotonic() + 2700
                        except Exception:
                            token = None
                    if token:
                        # Only the official server sees this in-process transport context.
                        message.metadata = ServerMessageMetadata(
                            request_context=SimpleNamespace(headers={"authorization": "Bearer " + token})
                        )
            await sink.send(message)


async def main():
    server = coordinator.create_server(allow_write=False, require_request_credentials=True)
    async with stdio_server() as (source, output):
        sink, requests = anyio.create_memory_object_stream(4)
        async with anyio.create_task_group() as group:
            group.start_soon(authorize, source, sink)
            await server.run(requests, output, server.create_initialization_options())
            group.cancel_scope.cancel()


if __name__ == "__main__":
    asyncio.run(main())
