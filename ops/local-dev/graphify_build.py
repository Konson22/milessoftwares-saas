"""Rebuild the graphify knowledge graph (graphify-out/) for this monorepo.

    py ops/local-dev/graphify_build.py

Use this instead of `graphify update .`. Every Laravel app here has its own
App\\Models\\User, App\\Support\\Money and so on. Read together, graphify takes
each of those names for one class and credits every app's use to whichever
app comes first. So each top-level folder is read on its own, with only the
shared packages beside it, and the results are joined.

No model is called: docs come from the cache the /graphify skill fills. Docs
that changed since are listed at the end; run `/graphify . --update` in
Claude Code to read them, then this script again. Pictures are left out by
.graphifyignore.
"""

from __future__ import annotations

import json
import os
import sys
from collections import Counter, defaultdict
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
OUT = ROOT / 'graphify-out'
SPEC = Path.home() / '.claude/skills/graphify/references/extraction-spec.md'
SHARED = 'packages'


def top(path: object) -> str:
    """The top-level folder of a repo file ('' for files in the root)."""
    text = str(path or '').replace('\\', '/')
    base = ROOT.as_posix() + '/'
    text = text[len(base):] if text.lower().startswith(base.lower()) else text
    return text.split('/')[0] if '/' in text else ''


def read_code(files: list[str]) -> tuple[list[dict], list[dict]]:
    from graphify.extract import extract

    groups: dict[str, list[Path]] = defaultdict(list)
    for f in files:
        groups[top(f)].append(Path(f))
    shared = groups.pop(SHARED, [])
    nodes: dict[str, dict] = {}
    edges: dict[str, dict] = {}
    for name, own in [(SHARED, []), *sorted(groups.items())]:
        result = extract(own + shared, cache_root=ROOT, root=ROOT)
        for n in result['nodes']:
            nodes.setdefault(n['id'], n)
        for e in result['edges']:
            edges.setdefault(json.dumps(e, sort_keys=True, default=str), e)
        print(f'  {name or "(root)"}: {len(own) or len(shared)} files', flush=True)
    return list(nodes.values()), list(edges.values())


def name_communities(graph, communities: dict[int, list[str]]) -> dict[int, str]:
    """'<app>: <its two most connected items>', framework names left out."""
    labels = {}
    for cid, members in communities.items():
        own = [m for m in members if m in graph and graph.nodes[m].get('source_file')]
        if not own:
            labels[cid] = f'Community {cid}'
            continue
        app = Counter(top(graph.nodes[m]['source_file']) for m in own).most_common(1)[0][0] or 'root'
        best: list[str] = []
        for m in sorted(own, key=graph.degree, reverse=True):
            label = str(graph.nodes[m].get('label') or m).replace('\\', '/').split('/')[-1][:32]
            if label not in best and not label.startswith('{closure'):
                best.append(label)
            if len(best) == 2:
                break
        labels[cid] = f'{app}: {", ".join(best)}' if best else app
    return labels


def main() -> int:
    from graphify.analyze import god_nodes, suggest_questions, surprising_connections
    from graphify.build import build_from_json
    from graphify.cache import check_semantic_cache
    from graphify.cli import _stamped_manifest_files
    from graphify.cluster import cluster, score_all
    from graphify.detect import detect, save_manifest
    from graphify.export import to_json
    from graphify.report import generate

    os.chdir(ROOT)
    OUT.mkdir(exist_ok=True)
    (OUT / '.graphify_root').write_text(str(ROOT), encoding='utf-8')
    (OUT / '.graphify_python').write_text(sys.executable, encoding='utf-8')

    found = detect(ROOT)
    files = found['files']
    print(f'{len(files.get("code", []))} code files, {len(files.get("document", []))} docs')
    nodes, edges = read_code(files.get('code', []))

    docs = [f for kind in ('document', 'paper') for f in files.get(kind, [])]
    doc_nodes, doc_edges, hyperedges, unread = check_semantic_cache(docs, root=ROOT, prompt_file=SPEC)
    seen = {n['id'] for n in nodes}
    for n in doc_nodes:
        n.setdefault('_origin', 'semantic')
        if n['id'] not in seen:
            seen.add(n['id'])
            nodes.append(n)
    for e in doc_edges:
        e.setdefault('_origin', 'semantic')

    extraction = {'nodes': nodes, 'edges': edges + doc_edges, 'hyperedges': hyperedges, 'input_tokens': 0, 'output_tokens': 0}
    graph = build_from_json(extraction, root=str(ROOT), directed=False)
    if graph.number_of_nodes() == 0:
        print('The graph came out empty; nothing was written.')
        return 1
    communities = cluster(graph)
    labels = name_communities(graph, communities)
    # A full rebuild: it may be smaller than the last one.
    if not to_json(graph, communities, str(OUT / 'graph.json'), force=True, community_labels=labels):
        return 1
    report = generate(
        graph, communities, score_all(graph, communities), labels, god_nodes(graph),
        surprising_connections(graph, communities), found, {'input': 0, 'output': 0}, str(ROOT),
        suggested_questions=suggest_questions(graph, communities, labels),
    )
    (OUT / 'GRAPH_REPORT.md').write_text(report, encoding='utf-8')
    (OUT / '.graphify_labels.json').write_text(json.dumps({str(k): v for k, v in labels.items()}, ensure_ascii=False), encoding='utf-8')

    stamped = _stamped_manifest_files(files, extraction, ROOT, partial_source_files=set(unread))
    done = {f for group in stamped.values() for f in group}
    save_manifest(stamped, root=str(ROOT), scan_corpus={f for group in files.values() for f in group}, clear_semantic=(set(docs) - done) or None)

    print(f'Graph: {graph.number_of_nodes()} nodes, {graph.number_of_edges()} edges, {len(communities)} communities')
    if unread:
        print(f'{len(unread)} docs not read since they changed (run /graphify . --update in Claude Code):', *unread, sep='\n  ')
    return 0


if __name__ == '__main__':
    raise SystemExit(main())
