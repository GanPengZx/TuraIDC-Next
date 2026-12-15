# 技术债执行计划

识别到但不在当前迭代处理的工作保留在此目录，并记录影响、优先级和重新评估条件。完整索引见[执行计划索引](../README.md)的「技术债」一节。

当前登记：

- [AI 助手与 AI 导购](ai-assistant-2026-10-26.md)：网页端 AI 助手已整体退役，改由用户自有 harness + AI Skill 说明书 + 开放接口密钥承接；`ai_conversations` 等四张表按「迁移只增不删表」保留，不再读写。
- [日志归档系统可靠性重构方案](log-archive-reliability-refactor-2026-08-01.md)：日志真源收敛、两阶段归档与冷热检索；四个 Phase 均等待产品确认与演练授权。
- [上游目录库存字段不可信](upstream-catalog-stock-unreliable-2026-08-26.md)：ZJMF `/cart/all` 的库存字段实测不可信（58% 与详情接口不一致），只记录未修复。
