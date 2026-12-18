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
  already_covered_paths?: string[];
  prev_completion_pct?: number;
  remaining_subtopic?: string | null;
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
  prevLeaves: number;
  todayLeaves: number;
  remainingLabels: string[];
  coveredLabels: string[];
  pct: number;
  todayDeltaPct: number;
  suggestedOutcome: "COMPLETED" | "PARTIAL" | "NOT_TAKEN";
} {
  const coveredSet = new Set(coveredKeys);
  const remainingLabels: string[] = [];
  const coveredLabels: string[] = [];
  let totalLeaves = 0;
  let coveredCount = 0;
  let prevCount = 0;
  let todayCount = 0;

  for (const lec of lectures) {
    if (!selectedLectureIds.includes(lec.id)) continue;
    const leaves = getLectureLeafPaths(lec);
    const prevSet = new Set(lec.already_covered_paths || []);
    for (const leaf of leaves) {
      totalLeaves++;
      const shortName = leaf.split(" → ").pop() || leaf;
      const isPrev = prevSet.has(leaf);
      const isToday = coveredSet.has(scopedTopicKey(lec.id, leaf));
      if (isToday) {
        todayCount++;
        coveredLabels.push(shortName);
      }
      if (isPrev) {
        prevCount++;
      }
      if (isPrev || isToday) {
        coveredCount++;
      } else {
        remainingLabels.push(shortName);
      }
    }
  }

  if (totalLeaves === 0) {
    return {
      totalLeaves: 0,
      coveredLeaves: 0,
      prevLeaves: 0,
      todayLeaves: 0,
      remainingLabels: [],
      coveredLabels: [],
      pct: 100,
      todayDeltaPct: 100,
      suggestedOutcome: "COMPLETED",
    };
  }

  const pct = Math.round((coveredCount / totalLeaves) * 100);
  const todayDeltaPct = todayCount === 0 ? 0 : Math.max(5, Math.round((todayCount / totalLeaves) * 100));
  const suggestedOutcome: "COMPLETED" | "PARTIAL" | "NOT_TAKEN" =
    todayCount === 0 && prevCount === 0
      ? "NOT_TAKEN"
      : coveredCount === totalLeaves
        ? "COMPLETED"
        : "PARTIAL";

  return {
    totalLeaves,
    coveredLeaves: coveredCount,
    prevLeaves: prevCount,
    todayLeaves: todayCount,
    remainingLabels,
    coveredLabels,
    pct,
    todayDeltaPct,
    suggestedOutcome,
  };
}

export interface DspSelectionDraftState {
  dsp_lecture_ids: number[];
  covered_topic_paths: string[];
  session_outcome: "COMPLETED" | "PARTIAL" | "CONTINUED" | "NOT_TAKEN";
  progress_pct_delta: string;
  remaining_subtopic: string;
  topic_name: string;
  lecture_no: string;
}

export function getUncoveredScopedKeys(lec: SelectableLectureShape): string[] {
  const prevSet = new Set(lec.already_covered_paths || []);
  return getLectureLeafPaths(lec)
    .filter((p) => !prevSet.has(p))
    .map((p) => scopedTopicKey(lec.id, p));
}

export function applyPrimaryLectureSelection(
  lectures: SelectableLectureShape[],
  base: DspSelectionDraftState,
  lecId: number | null
): DspSelectionDraftState {
  if (!lecId) {
    return {
      ...base,
      dsp_lecture_ids: [],
      covered_topic_paths: [],
      remaining_subtopic: "",
      progress_pct_delta: "0",
    };
  }
  const lec = lectures.find((l) => l.id === lecId);
  if (!lec) return base;
  const leaves = getLectureLeafPaths(lec);
  const prevSet = new Set(lec.already_covered_paths || []);
  const pendingLabels = leaves
    .filter((p) => !prevSet.has(p))
    .map((p) => p.split(" → ").pop() || p);

  // Start with topic checkboxes UNTICKED so the teacher explicitly ticks completed topics,
  // then selects % complete right below.
  return {
    ...base,
    dsp_lecture_ids: [lecId],
    covered_topic_paths: [],
    topic_name: "",
    lecture_no: `L${lec.lecture_no}`,
    session_outcome: "PARTIAL",
    progress_pct_delta: "0",
    remaining_subtopic: pendingLabels.join(", ").slice(0, 255),
  };
}

export function applyTopicKeysToggle(
  lectures: SelectableLectureShape[],
  base: DspSelectionDraftState,
  nextIds: number[],
  nextCoveredKeys: string[]
): DspSelectionDraftState {
  const summary = summarizeSelectedLectureTopics(lectures, nextIds, nextCoveredKeys);
  const chosen = lectures.filter((l) => nextIds.includes(l.id));
  const hasTree = summary.totalLeaves > 0;
  let nextTopic = base.topic_name;

  if (summary.coveredLabels.length > 0 && nextIds.length > 0) {
    nextTopic = summary.coveredLabels.join(", ").slice(0, 255);
  } else {
    const manualFallbackKeys = nextCoveredKeys
      .filter((k) => /^L\d+::/.test(k))
      .map((k) => k.replace(/^L\d+::/, "").split(" → ").pop() || "");
    if (manualFallbackKeys.length > 0) {
      nextTopic = Array.from(new Set(manualFallbackKeys)).join(", ").slice(0, 255);
    } else if (nextCoveredKeys.length === 0) {
      nextTopic = "";
    }
  }

  const prevPct = chosen.reduce((acc, l) => Math.max(acc, l.prev_completion_pct ?? 0), 0);

  if (hasTree) {
    return {
      ...base,
      dsp_lecture_ids: nextIds,
      covered_topic_paths: nextCoveredKeys,
      topic_name: nextTopic,
      lecture_no: chosen.length > 0 ? chosen.map((l) => `L${l.lecture_no}`).join(", ") : base.lecture_no,
      progress_pct_delta: String(summary.todayDeltaPct),
      session_outcome: summary.suggestedOutcome,
      remaining_subtopic: summary.remainingLabels.join(", ").slice(0, 255),
    };
  }

  // Fallback for lectures with a single main topic (no separate subtopic list)
  const tickedCount = nextCoveredKeys.length;
  const targetPct = tickedCount > 0 ? 100 : prevPct;
  const delta = tickedCount > 0 ? (prevPct > 0 ? Math.max(10, 100 - prevPct) : 100) : 0;

  return {
    ...base,
    dsp_lecture_ids: nextIds,
    covered_topic_paths: nextCoveredKeys,
    topic_name: nextTopic,
    lecture_no: chosen.length > 0 ? chosen.map((l) => `L${l.lecture_no}`).join(", ") : base.lecture_no,
    progress_pct_delta: String(delta),
    session_outcome: targetPct >= 100 ? "COMPLETED" : "PARTIAL",
    remaining_subtopic: "",
  };
}

export function applyQuickOutcome(
  lectures: SelectableLectureShape[],
  base: DspSelectionDraftState,
  mode: "COMPLETED" | "RUNNING" | "NOT_TAKEN",
  targetTotalPct = 50
): DspSelectionDraftState {
  const chosen = lectures.filter((l) => base.dsp_lecture_ids.includes(l.id));
  const prevPct = chosen.reduce((acc, l) => Math.max(acc, l.prev_completion_pct ?? 0), 0);

  if (mode === "NOT_TAKEN") {
    return {
      ...base,
      session_outcome: "NOT_TAKEN",
      progress_pct_delta: "0",
    };
  }

  if (mode === "COMPLETED") {
    const delta = prevPct > 0 ? Math.max(10, 100 - prevPct) : 100;
    return {
      ...base,
      session_outcome: "COMPLETED",
      progress_pct_delta: String(delta),
      remaining_subtopic: "",
      topic_name: base.topic_name.trim() || chosen.map((c) => c.topic_name).join(", ").slice(0, 255),
    };
  }

  const bounded = Math.max(prevPct > 0 ? prevPct : 5, Math.min(95, targetTotalPct));
  const delta = Math.max(0, bounded - prevPct);
  return {
    ...base,
    session_outcome: "PARTIAL",
    progress_pct_delta: String(delta),
    topic_name: base.topic_name.trim() || chosen.map((c) => c.topic_name).join(", ").slice(0, 255),
  };
}
