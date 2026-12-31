cmake_minimum_required(VERSION 3.14)
project(zvec_ffi CXX)

# C++17: required by the SDK headers (std::optional etc. in zvec/db/*.h).
set(CMAKE_CXX_STANDARD 17)
set(CMAKE_CXX_STANDARD_REQUIRED ON)
# PIC: the adapter is dlopen'ed into the PHP process as a shared library.
set(CMAKE_POSITION_INDEPENDENT_CODE ON)

# Official prebuilt zvec SDK, fetched by ../fetch_zvec_sdk.sh.
set(ZVEC_SDK_DIR "${CMAKE_CURRENT_SOURCE_DIR}/../sdk" CACHE PATH "zvec SDK root")
set(ZVEC_SDK_LIB "${ZVEC_SDK_DIR}/lib/${CMAKE_SHARED_LIBRARY_PREFIX}zvec${CMAKE_SHARED_LIBRARY_SUFFIX}")

if(NOT EXISTS "${ZVEC_SDK_LIB}")
    message(FATAL_ERROR "zvec SDK not found at ${ZVEC_SDK_DIR}. Run ./fetch_zvec_sdk.sh first.")
endif()

add_library(zvec_ffi SHARED zvec_ffi.cc)

target_include_directories(zvec_ffi PRIVATE "${ZVEC_SDK_DIR}/include")
# ${CMAKE_DL_LIBS} provides dlsym()/dladdr(), used by global_config_ptr() (#215).
target_link_libraries(zvec_ffi PRIVATE "${ZVEC_SDK_LIB}" ${CMAKE_DL_LIBS})

# Linux builds embed libstdc++/libgcc like the SDK itself does, so the adapter
# runs on hosts without libstdc++ (php:*-alpine) or with an older one, and its
# operator new/delete match the SDK's local copies instead of the system
# libstdc++ (#228). macOS shares one system libc++ between both libraries.
if(CMAKE_SYSTEM_NAME STREQUAL "Linux")
    set(ZVEC_FFI_STATIC_LIBSTDCXX_DEFAULT ON)
else()
    set(ZVEC_FFI_STATIC_LIBSTDCXX_DEFAULT OFF)
endif()
option(ZVEC_FFI_STATIC_LIBSTDCXX "Link libstdc++ and libgcc statically" ${ZVEC_FFI_STATIC_LIBSTDCXX_DEFAULT})
if(ZVEC_FFI_STATIC_LIBSTDCXX)
    # Keep the embedded runtime private (GH#215): if its symbols stay exported,
    # the dynamic linker binds part of them to the system libstdc++ that PHP
    # already has loaded (via libxml2/libicu), mixing two runtimes -> segfault
    # in std::ostream inside zvec::*IndexParams::to_string().
    target_link_options(zvec_ffi PRIVATE -static-libstdc++ -static-libgcc -Wl,--exclude-libs,ALL)
elseif(CMAKE_SYSTEM_NAME STREQUAL "Linux")
    # An old CMakeCache.txt keeps OFF even though the default changed (#298).
    message(WARNING "ZVEC_FFI_STATIC_LIBSTDCXX is OFF: the adapter will use the system "
        "libstdc++, which can crash together with libzvec. If you did not set it, delete "
        "the build directory or pass -DZVEC_FFI_STATIC_LIBSTDCXX=ON.")
endif()

# libzvec is always shipped next to libzvec_ffi (lib/ for Composer installs,
# ffi/build/ for local builds), so resolve it relative to the adapter itself.
if(APPLE)
    set_target_properties(zvec_ffi PROPERTIES INSTALL_RPATH "@loader_path")
else()
    set_target_properties(zvec_ffi PROPERTIES INSTALL_RPATH "$ORIGIN")
endif()
set_target_properties(zvec_ffi PROPERTIES BUILD_WITH_INSTALL_RPATH ON)

add_custom_command(TARGET zvec_ffi POST_BUILD
    COMMAND ${CMAKE_COMMAND} -E copy_if_different "${ZVEC_SDK_LIB}" "$<TARGET_FILE_DIR:zvec_ffi>"
)
