#ifndef ZVEC_GLOBAL_CONFIG_H
#define ZVEC_GLOBAL_CONFIG_H

// Access to the one GlobalConfig that lives inside libzvec. Shared by the FFI
// adapter (ffi/zvec_ffi.cc) and the legacy extension (php-ext/zvec_collection.cc).
//
// GlobalConfig::Instance() is an inline function-local static, defined through
// ailego::Singleton<GlobalConfig> and already instantiated inside libzvec. If our
// module instantiated the same template, it would share the exported object with
// libzvec but have its own init guard. The constructor would then run twice, which
// resets config values, and so would the destructor at process exit, which corrupts
// the heap (SIGABRT, verified with valgrind). So never write
// `GlobalConfig::Instance()` in our code (#215).
//
// How the instance is found with the zvec v0.9.0 SDK:
// - macOS and Linux aarch64 (glibc and musl) export Instance(), so dlsym() finds it.
// - Linux x86_64 hides Instance(). It exports only the object (GNU_UNIQUE on glibc,
//   GLOBAL on musl) and keeps the init guard as a local symbol. We read the guard
//   from the .symtab of libzvec.so and run the same guard sequence as the inline
//   Instance(): construct the object in its exported storage and mark the guard
//   done. Later calls inside libzvec see the guard and reuse the object.
//
// The second way needs an unstripped libzvec.so. Without .symtab the lookup returns
// nullptr and init() fails with an error; nothing is written to guessed memory.
//
// The official C API (zvec_initialize()) cannot replace this: it is in a separate
// libzvec_c_api.so with its own hidden GlobalConfig.

#include <cstdio>
#include <cstdlib>
#include <cstring>
#include <dlfcn.h>
#include <new>
#include <vector>
#ifdef __linux__
#include <cxxabi.h>
#include <elf.h>
#endif
#include <zvec/db/config.h>

namespace zvec_php {

#ifdef __linux__
// Finds a data symbol of exactly `size` bytes in the .symtab of the library that
// contains `anchor`. Returns nullptr when it is missing or does not look as expected.
static void *find_elf_object(const void *anchor, const char *wanted, size_t size) {
    Dl_info info;
    if (!anchor || !dladdr(anchor, &info) || !info.dli_fbase || !info.dli_fname) {
        return nullptr;
    }
    FILE *file = fopen(info.dli_fname, "rb");
    if (!file) {
        return nullptr;
    }
    auto read_at = [file](Elf64_Off offset, void *out, size_t bytes) {
        return fseek(file, static_cast<long>(offset), SEEK_SET) == 0 &&
               fread(out, 1, bytes, file) == bytes;
    };
    void *result = nullptr;
    Elf64_Ehdr ehdr;
    std::vector<Elf64_Shdr> sections;
    if (read_at(0, &ehdr, sizeof(ehdr)) && memcmp(ehdr.e_ident, ELFMAG, SELFMAG) == 0 &&
        ehdr.e_ident[EI_CLASS] == ELFCLASS64 && ehdr.e_shentsize == sizeof(Elf64_Shdr) &&
        ehdr.e_shnum > 0 && ehdr.e_shoff != 0) {
        sections.resize(ehdr.e_shnum);
        if (!read_at(ehdr.e_shoff, sections.data(), sections.size() * sizeof(Elf64_Shdr))) {
            sections.clear();
        }
    }
    const size_t wanted_size = strlen(wanted) + 1;
    for (const auto &section : sections) {
        if (section.sh_type != SHT_SYMTAB || section.sh_link >= sections.size() ||
            section.sh_entsize != sizeof(Elf64_Sym) || section.sh_size == 0) {
            continue;
        }
        const Elf64_Shdr &strtab = sections[section.sh_link];
        std::vector<char> names(strtab.sh_size);
        std::vector<Elf64_Sym> symbols(section.sh_size / sizeof(Elf64_Sym));
        if (!read_at(strtab.sh_offset, names.data(), names.size()) ||
            !read_at(section.sh_offset, symbols.data(), symbols.size() * sizeof(Elf64_Sym))) {
            continue;
        }
        for (const auto &symbol : symbols) {
            if (symbol.st_name >= names.size() || wanted_size > names.size() - symbol.st_name ||
                memcmp(names.data() + symbol.st_name, wanted, wanted_size) != 0) {
                continue;
            }
            // The guard is written to, so it must be data in a writable, loaded section.
            const Elf64_Xword needed = SHF_ALLOC | SHF_WRITE;
            if (ELF64_ST_TYPE(symbol.st_info) == STT_OBJECT && symbol.st_size == size &&
                symbol.st_value != 0 && symbol.st_shndx < sections.size() &&
                (sections[symbol.st_shndx].sh_flags & needed) == needed) {
                result = static_cast<char *>(info.dli_fbase) + symbol.st_value;
            }
            break;
        }
        break; // An ELF file has at most one .symtab.
    }
    fclose(file);
    return result;
}

static zvec::GlobalConfig *&constructed_global_config() {
    static zvec::GlobalConfig *config = nullptr;
    return config;
}

// libzvec registers no destructor for an object it did not construct, so we do.
static void destroy_global_config() {
    auto *&config = constructed_global_config();
    if (config) {
        config->~GlobalConfig();
        config = nullptr;
    }
}

static zvec::GlobalConfig *construct_global_config() {
    void *object =
        dlsym(RTLD_DEFAULT, "_ZZN4zvec6ailego9SingletonINS_12GlobalConfigEE8InstanceEvE3obj");
    auto *guard = static_cast<abi::__guard *>(
        find_elf_object(object, "_ZGVZN4zvec6ailego9SingletonINS_12GlobalConfigEE8InstanceEvE3obj",
                        sizeof(abi::__guard)));
    if (!guard) {
        return nullptr;
    }
    if (abi::__cxa_guard_acquire(guard)) {
        try {
            constructed_global_config() = ::new (object) zvec::GlobalConfig();
        } catch (...) {
            abi::__cxa_guard_abort(guard);
            throw;
        }
        abi::__cxa_guard_release(guard);
        std::atexit(destroy_global_config);
    }
    return static_cast<zvec::GlobalConfig *>(object);
}
#endif

// Returns nullptr when libzvec has no usable instance.
static zvec::GlobalConfig *global_config() {
    using Fn = zvec::GlobalConfig &(*)();
    static Fn fn = reinterpret_cast<Fn>(
        dlsym(RTLD_DEFAULT, "_ZN4zvec6ailego9SingletonINS_12GlobalConfigEE8InstanceEv"));
    if (fn) {
        return &fn();
    }
#ifdef __linux__
    static zvec::GlobalConfig *config = construct_global_config();
    return config;
#else
    return nullptr;
#endif
}

} // namespace zvec_php

#endif
