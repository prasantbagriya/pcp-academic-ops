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
 * Convert nested tree into flat indented rows (with full hierarchical path keys) for clean display in tables.
 */
export function flattenTopicTreeIndented(
  nodes?: DspTopicNode[] | null,
  depth = 0,
  prefix = ""
): Array<{ label: string; path: string; depth: number }> {
  if (!Array.isArray(nodes) || nodes.length === 0 || depth > 8) return [];
  const out: Array<{ label: string; path: string; depth: number }> = [];
  for (const node of nodes) {
    const label = (node.topic || "").trim();
    if (!label) continue;
    const path = prefix ? `${prefix} → ${label}` : label;
    out.push({ label, path, depth });
    const kids = getTopicChildren(node);
    if (kids.length > 0) {
      out.push(...flattenTopicTreeIndented(kids, depth + 1, path));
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
  prev_topic_progress?: Record<string, number>;
  topic_progress?: Record<string, number>;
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
  topic_progress?: Record<string, number>;
  session_outcome: "COMPLETED" | "PARTIAL" | "CONTINUED" | "NOT_TAKEN";
  progress_pct_delta: string;
  remaining_subtopic: string;
  topic_name: string;
  lecture_no: string;
}

export interface HierarchicalTopicNodeStat {
  label: string;
  path: string;
  depth: number;
  isLeaf: boolean;
  prevPct: number;
  todayDelta: number;
  totalPct: number;
  leafPaths: string[];
}

export interface LectureHierarchyRollup {
  nodes: HierarchicalTopicNodeStat[];
  nodeByPath: Record<string, HierarchicalTopicNodeStat>;
  overallPct: number;
  prevOverallPct: number;
  todayOverallDelta: number;
  coveredTodayLabels: string[];
  remainingLabels: string[];
  totalLeaves: number;
  completedLeaves: number;
}

/**
 * Normalize a lecture's topics (nested tree -> comma-split subtopics -> fallback single topic) into DspTopicNode[].
 */
export function getNormalizedLectureTree(lec: SelectableLectureShape): DspTopicNode[] {
  if (Array.isArray(lec.topics) && lec.topics.length > 0) {
    return lec.topics;
  }
  const leaves = getLectureLeafPaths(lec);
  if (leaves.length > 0) {
    return leaves.map((label) => ({ topic: label, children: [] }));
  }
  const fallback = (lec.topic_name || "").trim();
  return fallback ? [{ topic: fallback, children: [] }] : [];
}

/**
 * Compute bottom-up equal-average hierarchical topic progress (0..100) for a single lecture.
 */
export function computeLectureHierarchyRollup(
  lec: SelectableLectureShape,
  coveredKeys: string[] = [],
  topicProgressMap: Record<string, number> = {}
): LectureHierarchyRollup {
  const tree = getNormalizedLectureTree(lec);
  const coveredSet = new Set(coveredKeys);
  const prevCoveredSet = new Set(lec.already_covered_paths || []);
  const prevProg = lec.prev_topic_progress || {};

  const flatOrdered: HierarchicalTopicNodeStat[] = [];
  const nodeByPath: Record<string, HierarchicalTopicNodeStat> = {};
  const coveredTodayLabels: string[] = [];
  const remainingLabels: string[] = [];
  let totalLeaves = 0;
  let completedLeaves = 0;

  function walk(nodes: DspTopicNode[], depth: number, prefix: string): {
    directTotalPcts: number[];
    directPrevPcts: number[];
    leafPaths: string[];
  } {
    const directTotalPcts: number[] = [];
    const directPrevPcts: number[] = [];
    const subtreeLeaves: string[] = [];

    for (const node of nodes) {
      const label = (node.topic || "").trim();
      if (!label) continue;
      const path = prefix ? `${prefix} → ${label}` : label;
      const kids = getTopicChildren(node);
      const isLeaf = kids.length === 0;
      const sKey = scopedTopicKey(lec.id, path);

      const rawPrev =
        typeof prevProg[path] === "number"
          ? prevProg[path]
          : prevCoveredSet.has(path)
            ? 100
            : 0;
      const prevClamped = Math.max(0, Math.min(100, Math.round(rawPrev)));

      const rawToday =
        typeof topicProgressMap[sKey] === "number"
          ? topicProgressMap[sKey]
          : coveredSet.has(sKey)
            ? Math.max(0, 100 - prevClamped)
            : 0;
      const todayClamped = Math.max(0, Math.min(100 - prevClamped, Math.round(rawToday)));

      if (isLeaf) {
        const totalPct = Math.min(100, prevClamped + todayClamped);
        const stat: HierarchicalTopicNodeStat = {
          label,
          path,
          depth,
          isLeaf: true,
          prevPct: prevClamped,
          todayDelta: todayClamped,
          totalPct,
          leafPaths: [path],
        };
        flatOrdered.push(stat);
        nodeByPath[path] = stat;
        directTotalPcts.push(totalPct);
        directPrevPcts.push(prevClamped);
        subtreeLeaves.push(path);

        totalLeaves++;
        if (totalPct >= 100) completedLeaves++;
        else remainingLabels.push(totalPct > 0 ? `${label} (${100 - totalPct}% left)` : label);
        if (todayClamped > 0) coveredTodayLabels.push(label);
      } else {
        const placeholderIndex = flatOrdered.length;
        const placeholder: HierarchicalTopicNodeStat = {
          label,
          path,
          depth,
          isLeaf: false,
          prevPct: prevClamped,
          todayDelta: todayClamped,
          totalPct: 0,
          leafPaths: [],
        };
        flatOrdered.push(placeholder);

        const childRes = walk(kids, depth + 1, path);
        const childTotalAvg =
          childRes.directTotalPcts.length > 0
            ? Math.round(
                childRes.directTotalPcts.reduce((a, b) => a + b, 0) / childRes.directTotalPcts.length
              )
            : Math.min(100, prevClamped + todayClamped);
        const childPrevAvg =
          childRes.directPrevPcts.length > 0
            ? Math.round(
                childRes.directPrevPcts.reduce((a, b) => a + b, 0) / childRes.directPrevPcts.length
              )
            : prevClamped;

        const finalized: HierarchicalTopicNodeStat = {
          ...placeholder,
          prevPct: childPrevAvg,
          todayDelta: Math.max(0, childTotalAvg - childPrevAvg),
          totalPct: childTotalAvg,
          leafPaths: childRes.leafPaths,
        };
        flatOrdered[placeholderIndex] = finalized;
        nodeByPath[path] = finalized;
        directTotalPcts.push(childTotalAvg);
        directPrevPcts.push(childPrevAvg);
        subtreeLeaves.push(...childRes.leafPaths);
      }
    }

    return { directTotalPcts, directPrevPcts, leafPaths: subtreeLeaves };
  }

  const rootRes = walk(tree, 0, "");
  const overallPct =
    rootRes.directTotalPcts.length > 0
      ? Math.round(
          rootRes.directTotalPcts.reduce((a, b) => a + b, 0) / rootRes.directTotalPcts.length
        )
      : 0;
  const prevOverallPct =
    rootRes.directPrevPcts.length > 0
      ? Math.round(
          rootRes.directPrevPcts.reduce((a, b) => a + b, 0) / rootRes.directPrevPcts.length
        )
      : Math.max(0, Math.min(100, lec.prev_completion_pct ?? 0));

  return {
    nodes: flatOrdered,
    nodeByPath,
    overallPct,
    prevOverallPct,
    todayOverallDelta: Math.max(0, overallPct - prevOverallPct),
    coveredTodayLabels: Array.from(new Set(coveredTodayLabels)),
    remainingLabels,
    totalLeaves,
    completedLeaves,
  };
}

/**
 * Recompute summary fields across selected lectures from covered_topic_paths and per-node topic_progress.
 */
export function buildDraftFromTopicState(
  lectures: SelectableLectureShape[],
  base: DspSelectionDraftState,
  nextIds: number[],
  nextCoveredKeys: string[],
  nextTopicProgress: Record<string, number>
): DspSelectionDraftState {
  const chosen = lectures.filter((l) => nextIds.includes(l.id));
  if (chosen.length === 0) {
    return {
      ...base,
      dsp_lecture_ids: [],
      covered_topic_paths: [],
      topic_progress: {},
      progress_pct_delta: "0",
      remaining_subtopic: "",
      topic_name: "",
    };
  }

  let sumOverall = 0;
  let sumPrev = 0;
  const coveredLabels: string[] = [];
  const remainingLabels: string[] = [];

  for (const lec of chosen) {
    const rollup = computeLectureHierarchyRollup(lec, nextCoveredKeys, nextTopicProgress);
    sumOverall += rollup.overallPct;
    sumPrev += rollup.prevOverallPct;
    coveredLabels.push(...rollup.coveredTodayLabels);
    remainingLabels.push(...rollup.remainingLabels);
  }

  const avgOverall = Math.round(sumOverall / chosen.length);
  const avgPrev = Math.round(sumPrev / chosen.length);
  const todayDelta = Math.max(0, avgOverall - avgPrev);
  const suggestedOutcome: "COMPLETED" | "PARTIAL" = avgOverall >= 100 ? "COMPLETED" : "PARTIAL";

  const nextTopic =
    coveredLabels.length > 0
      ? Array.from(new Set(coveredLabels)).join(", ").slice(0, 255)
      : base.topic_name;

  return {
    ...base,
    dsp_lecture_ids: nextIds,
    covered_topic_paths: nextCoveredKeys,
    topic_progress: nextTopicProgress,
    lecture_no: chosen.map((l) => `L${l.lecture_no}`).join(", "),
    topic_name: nextTopic,
    progress_pct_delta: String(todayDelta),
    session_outcome: suggestedOutcome,
    remaining_subtopic: avgOverall >= 100 ? "" : Array.from(new Set(remainingLabels)).join(", ").slice(0, 255),
  };
}

/**
 * Apply target total percentage (0..100) to a single leaf node or an entire parent subtree for a lecture.
 */
export function applyHierarchicalNodeProgress(
  lectures: SelectableLectureShape[],
  base: DspSelectionDraftState,
  lecId: number,
  nodePath: string,
  targetTotalPct: number
): DspSelectionDraftState {
  const lec = lectures.find((l) => l.id === lecId);
  if (!lec) return base;

  const currentProg = { ...(base.topic_progress || {}) };
  const coveredSet = new Set(base.covered_topic_paths || []);
  const rollup = computeLectureHierarchyRollup(lec, base.covered_topic_paths, currentProg);
  const targetNode = rollup.nodeByPath[nodePath];
  const affectedLeafPaths = targetNode ? targetNode.leafPaths : [nodePath];

  for (const lp of affectedLeafPaths) {
    const stat = rollup.nodeByPath[lp];
    const leafPrev = stat ? stat.prevPct : 0;
    const clampedTarget = Math.max(leafPrev, Math.min(100, Math.round(targetTotalPct)));
    const delta = Math.max(0, clampedTarget - leafPrev);
    const sKey = scopedTopicKey(lecId, lp);

    if (delta > 0) {
      currentProg[sKey] = delta;
    } else {
      delete currentProg[sKey];
    }

    if (leafPrev < 100 && clampedTarget >= 100) {
      coveredSet.add(sKey);
    } else {
      coveredSet.delete(sKey);
    }
  }

  const nextIds = base.dsp_lecture_ids.includes(lecId)
    ? base.dsp_lecture_ids
    : [...base.dsp_lecture_ids, lecId];

  return buildDraftFromTopicState(
    lectures,
    base,
    nextIds,
    Array.from(coveredSet),
    currentProg
  );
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
      topic_progress: {},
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
    topic_progress: {},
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
    const nextProg = { ...(base.topic_progress || {}) };
    const coveredSet = new Set(base.covered_topic_paths || []);
    for (const lec of chosen) {
      const rollup = computeLectureHierarchyRollup(lec, base.covered_topic_paths, nextProg);
      for (const lp of Object.keys(rollup.nodeByPath)) {
        const sKey = scopedTopicKey(lec.id, lp);
        delete nextProg[sKey];
        coveredSet.delete(sKey);
      }
    }
    return {
      ...base,
      topic_progress: nextProg,
      covered_topic_paths: Array.from(coveredSet),
      session_outcome: "NOT_TAKEN",
      progress_pct_delta: "0",
    };
  }

  if (mode === "COMPLETED") {
    let nextDraft: DspSelectionDraftState = { ...base };
    for (const lec of chosen) {
      const tree = getNormalizedLectureTree(lec);
      for (const root of tree) {
        const label = (root.topic || "").trim();
        if (label) {
          nextDraft = applyHierarchicalNodeProgress(lectures, nextDraft, lec.id, label, 100);
        }
      }
    }
    const delta = prevPct > 0 ? Math.max(10, 100 - prevPct) : 100;
    return {
      ...nextDraft,
      session_outcome: "COMPLETED",
      progress_pct_delta: String(nextDraft.progress_pct_delta && Number(nextDraft.progress_pct_delta) > 0 ? nextDraft.progress_pct_delta : delta),
      remaining_subtopic: "",
      topic_name: nextDraft.topic_name.trim() || chosen.map((c) => c.topic_name).join(", ").slice(0, 255),
    };
  }

  const bounded = Math.max(prevPct > 0 ? prevPct : 5, Math.min(95, targetTotalPct));
  let nextDraft: DspSelectionDraftState = { ...base };
  for (const lec of chosen) {
    const tree = getNormalizedLectureTree(lec);
    for (const root of tree) {
      const label = (root.topic || "").trim();
      if (label) {
        nextDraft = applyHierarchicalNodeProgress(lectures, nextDraft, lec.id, label, bounded);
      }
    }
  }
  const delta = Math.max(0, bounded - prevPct);
  return {
    ...nextDraft,
    session_outcome: "PARTIAL",
    progress_pct_delta:
      nextDraft.progress_pct_delta && Number(nextDraft.progress_pct_delta) > 0
        ? nextDraft.progress_pct_delta
        : String(delta),
    topic_name: nextDraft.topic_name.trim() || chosen.map((c) => c.topic_name).join(", ").slice(0, 255),
  };
}

/**
 * Synchronize top-level EOD status ('COMPLETED' | 'IN_PROCESS' | 'PENDING' | 'NOT_COMPLETED')
 * with DSP lecture topic progress cleanly so status pills and topic trees never conflict.
 */
export function applyEodStatusChange(
  lectures: SelectableLectureShape[],
  base: DspSelectionDraftState,
  nextStatus: "COMPLETED" | "IN_PROCESS" | "PENDING" | "NOT_COMPLETED"
): DspSelectionDraftState {
  if (base.dsp_lecture_ids.length === 0) {
    return base;
  }
  if (nextStatus === "COMPLETED") {
    return applyQuickOutcome(lectures, base, "COMPLETED", 100);
  }
  if (nextStatus === "NOT_COMPLETED") {
    return applyQuickOutcome(lectures, base, "NOT_TAKEN", 0);
  }
  // Switching from Completed (100%) to In Process / Pending keeps any partial picks or re-opens at 50% if all were 100%
  if (nextStatus === "IN_PROCESS" && Number(base.progress_pct_delta || 0) >= 100) {
    return {
      ...base,
      session_outcome: "PARTIAL",
    };
  }
  return {
    ...base,
    session_outcome: nextStatus === "PENDING" && Number(base.progress_pct_delta || 0) === 0 ? "NOT_TAKEN" : "PARTIAL",
  };
}
