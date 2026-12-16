.PHONY: test test-laravel test-python test-node scan

test: test-laravel test-python test-node

test-laravel:
	cd laravel && php artisan test

test-python:
	cd ch02-model-api/python && python3 -m unittest -v
	cd ch04-structured-output/python && python3 -m unittest -v
	cd ch05-tool-calling/python && python3 -m unittest -v
	cd ch06-rag/python && python3 -m unittest -v
	cd ch07-agent/python && python3 -m unittest -v

test-node:
	node --test "ch*/node/*.test.mjs"

scan:
	gitleaks dir . --config .gitleaks.toml --redact
