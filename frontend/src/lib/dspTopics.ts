export interface DspTopicNode {
  topic: string;
  subtopics?: string[];
  children?: DspTopicNode[];
}

/**
 * Normalize legacy `{ topic, subtopics: string[] }` or recursive `{ topic, children: DspTopicNode[] }`
 * into a clean recursive tree.
 */
export function getTopicChildren(node: DspTopicNode): DspTopicNode[] {
  if (Array.isArray(node.children) && node.children.length > 0) {
    return node.children;
  }
  if (Array.isArray(node.subtopics) && node.subtopics.length > 0) {
    return node.subtopics
      .filter((s) => typeof s === "string" && s.trim().length > 0)
      .map((s) => ({ topic: s.trim(), children: [] }));
  }
  return [];
}

/**
 * Flatten a recursive topic tree into readable single-line paths like `Kinematics → 1D → Graphs`.
 */
export function flattenTopicTreePaths(nodes?: DspTopicNode[] | null, prefix = ""): string[] {
  if (!Array.isArray(nodes) || nodes.length === 0) return [];
  const out: string[] = [];
  for (const node of nodes) {
    const label = (node.topic || "").trim();
    if (!label) continue;
    const full = prefix ? `${prefix} → ${label}` : label;
    const kids = getTopicChildren(node);
    if (kids.length === 0) {
      out.push(full);
    } else {
      out.push(...flattenTopicTreePaths(kids, full));
    }
  }
  return out;
}

/**
 * Convert nested tree into flat indented rows for clean display in tables.
 */
export function flattenTopicTreeIndented(
  nodes?: DspTopicNode[] | null,
  depth = 0
): Array<{ label: string; depth: number }> {
  if (!Array.isArray(nodes) || nodes.length === 0 || depth > 8) return [];
  const out: Array<{ label: string; depth: number }> = [];
  for (const node of nodes) {
    const label = (node.topic || "").trim();
    if (!label) continue;
    out.push({ label, depth });
    const kids = getTopicChildren(node);
    if (kids.length > 0) {
      out.push(...flattenTopicTreeIndented(kids, depth + 1));
    }
  }
  return out;
}
