<?php

use App\Support\RecordLookup;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\SQLiteConnection;

function recordLookupQuery(): Builder
{
    return (new Builder(new SQLiteConnection(new PDO('sqlite::memory:'))))->from('servers');
}

it('matches the id only for an all-digit value', function () {
    $query = RecordLookup::whereIdOr(recordLookupQuery(), '12', 'name', 'hostname');

    expect($query->toSql())->toBe('select * from "servers" where ("id" = ? or "name" = ? or "hostname" = ?)')
        ->and($query->getBindings())->toBe([12, '12', '12']);
});

it('never compares a value with letters or punctuation against the id', function (string $value) {
    $query = RecordLookup::whereIdOr(recordLookupQuery(), $value, 'name', 'hostname');

    expect($query->toSql())->toBe('select * from "servers" where ("name" = ? or "hostname" = ?)')
        ->and($query->getBindings())->toBe([$value, $value]);
})->with(['12-web', '12 ', '1e3', '-12', '12.0', '']);

it('matches nothing for a non-numeric value when the id is the only column', function () {
    $query = RecordLookup::whereIdOr(recordLookupQuery(), 'web-1');

    expect($query->toSql())->toBe('select * from "servers" where (1 = 0)');
});

it('keeps its OR inside a group so other constraints still apply', function () {
    $query = RecordLookup::whereIdOr(recordLookupQuery()->where('is_ignored', false), '7', 'name');

    expect($query->toSql())->toBe('select * from "servers" where "is_ignored" = ? and ("id" = ? or "name" = ?)');
});
