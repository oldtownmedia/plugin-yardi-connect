# Agent Instructions

## Code Review Rules

Our team includes nondevelopers who build with AI. Make every finding understandable and actionable for them while retaining enough technical detail for a coding agent to fix it.

- Use a plain-language title describing the user-facing problem. Keep the priority label, and explain its urgency in words without changing the review's severity criteria.
- Start with what could go wrong and when. Explain the consequence before naming functions, parameters, or implementation details. Use familiar words and explain necessary technical terms.
- End with a concrete next step for the coding agent. Identify any decision that requires the person's judgment. Distinguish confirmed problems from conditional risks and state what still needs verification. Keep findings concise and grounded in evidence; these presentation rules do not lower the threshold for reporting an issue.
