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

export interface SelectableLectureShape {
  id: number;
  lecture_no: number;
  lecture_name?: string | null;
  topic_name: string;
  subtopic?: string | null;
  topics?: DspTopicNode[];
}

export function scopedTopicKey(lectureId: number, path: string): string {
  return `L${lectureId}::${path}`;
}

/**
 * Returns every leaf path inside a lecture's nested topic tree (falling back to comma/newline subtopic text).
 */
export function getLectureLeafPaths(lec: SelectableLectureShape): string[] {
  const fromTree = flattenTopicTreePaths(lec.topics);
  if (fromTree.length > 0) return Array.from(new Set(fromTree));
  const rawSub = (lec.subtopic || "").trim();
  if (!rawSub) return [];
  return Array.from(
    new Set(
      rawSub
        .split(/[\n,;]+/)
        .map((s) => s.trim())
        .filter(Boolean)
    )
  );
}

export function getLectureScopedLeafKeys(lec: SelectableLectureShape): string[] {
  return getLectureLeafPaths(lec).map((p) => scopedTopicKey(lec.id, p));
}

export function getSubtreeLeafPaths(node: DspTopicNode, prefix = ""): string[] {
  const label = (node.topic || "").trim();
  if (!label) return [];
  const full = prefix ? `${prefix} → ${label}` : label;
  const kids = getTopicChildren(node);
  if (kids.length === 0) return [full];
  const out: string[] = [];
  for (const kid of kids) {
    out.push(...getSubtreeLeafPaths(kid, full));
  }
  return out;
}

export function summarizeSelectedLectureTopics(
  lectures: SelectableLectureShape[],
  selectedLectureIds: number[],
  coveredKeys: string[]
): {
  totalLeaves: number;
  coveredLeaves: number;
  remainingLabels: string[];
  coveredLabels: string[];
  pct: number;
  suggestedOutcome: "COMPLETED" | "PARTIAL" | "NOT_TAKEN";
} {
  const coveredSet = new Set(coveredKeys);
  const remainingLabels: string[] = [];
  const coveredLabels: string[] = [];
  let totalLeaves = 0;
  let coveredCount = 0;

  for (const lec of lectures) {
    if (!selectedLectureIds.includes(lec.id)) continue;
    const leaves = getLectureLeafPaths(lec);
    for (const leaf of leaves) {
      totalLeaves++;
      const shortName = leaf.split(" → ").pop() || leaf;
      if (coveredSet.has(scopedTopicKey(lec.id, leaf))) {
        coveredCount++;
        coveredLabels.push(shortName);
      } else {
        remainingLabels.push(shortName);
      }
    }
  }

  if (totalLeaves === 0) {
    return {
      totalLeaves: 0,
      coveredLeaves: 0,
      remainingLabels: [],
      coveredLabels: [],
      pct: 100,
      suggestedOutcome: "COMPLETED",
    };
  }

  const pct = Math.round((coveredCount / totalLeaves) * 100);
  const suggestedOutcome: "COMPLETED" | "PARTIAL" | "NOT_TAKEN" =
    coveredCount === 0 ? "NOT_TAKEN" : coveredCount === totalLeaves ? "COMPLETED" : "PARTIAL";

  return {
    totalLeaves,
    coveredLeaves: coveredCount,
    remainingLabels,
    coveredLabels,
    pct,
    suggestedOutcome,
  };
}
